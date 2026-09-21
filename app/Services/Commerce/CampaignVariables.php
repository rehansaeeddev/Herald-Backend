<?php

namespace App\Services\Commerce;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Shop;

/**
 * Resolves a campaign's variable mapping into the positional body values every
 * scheduled_sends row carries (item 33c). The SendQueue worker turns that array
 * into Meta's body component IN ORDER, so the order produced here MUST follow the
 * template's send_spec.body_vars — a named ({{first_name}}) and a synced-from-Meta
 * positional ({{1}}) template only line up if we keep that order, otherwise two
 * values silently swap at Meta.
 *
 * A mapping is keyed by body-variable name; each entry is either a contact field
 * (first_name / full_name / shop_name) or a fixed value sent to everyone. An empty
 * contact field (no name, a phone-number "name", the app's "Customer" placeholder)
 * falls back to the campaign's variable_fallback, so nobody ever gets "Hi ,".
 */
class CampaignVariables
{
    /** Contact-derived sources a variable may map to. */
    public const CONTACT_FIELDS = ['first_name', 'full_name', 'shop_name'];

    /** A sensible ceiling for a fixed value — Meta caps the whole body at 1024. */
    public const MAX_FIXED_LENGTH = 200;

    /** The fallback used when a campaign sets none. */
    public const DEFAULT_FALLBACK = 'there';

    /**
     * Names that aren't real names — the app stores "Customer" when Shopify gives
     * it none (CustomerLookup). Matched case-insensitively against the whole name.
     */
    private const PLACEHOLDER_NAMES = ['customer'];

    /**
     * The positional body values for one recipient, in send_spec.body_vars order.
     *
     * @param  array<int, string>  $bodyVars
     * @return array<int, string>
     */
    public function resolve(Shop $shop, Campaign $campaign, Contact $contact, array $bodyVars): array
    {
        $mapping = (array) ($campaign->template_variables ?? []);
        $fallback = $this->fallback($campaign);

        $values = [];
        foreach ($bodyVars as $var) {
            $resolved = $this->resolveOne($mapping[$var] ?? null, $contact, $shop);
            $values[] = ($resolved === null || $resolved === '') ? $fallback : $resolved;
        }

        return $values;
    }

    /** One mapping entry → its value, or null when a contact field is empty. */
    private function resolveOne(mixed $entry, Contact $contact, Shop $shop): ?string
    {
        if (! is_array($entry)) {
            return null;
        }

        if (($entry['source'] ?? null) === 'fixed') {
            return (string) ($entry['value'] ?? '');
        }

        if (($entry['source'] ?? null) === 'contact_field') {
            return match ($entry['field'] ?? null) {
                'first_name' => $this->firstName($contact->name),
                'full_name' => $this->cleanName($contact->name),
                'shop_name' => $this->clean($shop->name),
                default => null,
            };
        }

        return null;
    }

    /** The fallback token, defaulting to "there" when the campaign sets none. */
    public function fallback(Campaign $campaign): string
    {
        $set = trim((string) ($campaign->variable_fallback ?? ''));

        return $set !== '' ? $set : self::DEFAULT_FALLBACK;
    }

    /** First name = the first name-like token, or null when there isn't one. */
    public function firstName(?string $name): ?string
    {
        $clean = $this->cleanName($name);
        if ($clean === null) {
            return null;
        }

        // The first token that actually contains a letter ("! Ali" → "Ali").
        foreach (explode(' ', $clean) as $token) {
            if (preg_match('/\p{L}/u', $token)) {
                return $token;
            }
        }

        return null;
    }

    /** A usable full name, or null when it's empty / a phone number / a placeholder. */
    private function cleanName(?string $name): ?string
    {
        $clean = $this->clean($name);
        if ($clean === null) {
            return null;
        }

        // "Customer" and friends are our own stand-ins, never a real name.
        if (in_array(mb_strtolower($clean), self::PLACEHOLDER_NAMES, true)) {
            return null;
        }

        // No letters at all → a phone number, digits or punctuation, never a name.
        if (! preg_match('/\p{L}/u', $clean)) {
            return null;
        }

        return $clean;
    }

    /** Trim + collapse internal whitespace; null when nothing is left. */
    private function clean(?string $value): ?string
    {
        $collapsed = trim(preg_replace('/\s+/', ' ', (string) $value));

        return $collapsed === '' ? null : $collapsed;
    }

    // ---- validation (the send modal mirrors these rules) ---------------------

    /**
     * Body variables with no valid mapping entry (unmapped or malformed), in order.
     *
     * @param  array<int, string>  $bodyVars
     * @param  array<string, mixed>  $mapping
     * @return array<int, string>
     */
    public function unmappedVars(array $bodyVars, array $mapping): array
    {
        $missing = [];
        foreach ($bodyVars as $var) {
            if (! $this->isMapped($mapping[$var] ?? null)) {
                $missing[] = $var;
            }
        }

        return $missing;
    }

    private function isMapped(mixed $entry): bool
    {
        if (! is_array($entry)) {
            return false;
        }

        if (($entry['source'] ?? null) === 'contact_field') {
            return in_array($entry['field'] ?? null, self::CONTACT_FIELDS, true);
        }

        if (($entry['source'] ?? null) === 'fixed') {
            return trim((string) ($entry['value'] ?? '')) !== '';
        }

        return false;
    }

    /**
     * WhatsApp parameter problems in a fixed value (or a fallback), as short
     * phrases naming what to remove. Empty when the value is clean. A fixed value
     * is identical for every recipient, so one bad value fails the whole campaign
     * at Meta — this catches it before send.
     *
     * @return array<int, string>
     */
    public function fixedValueProblems(string $value): array
    {
        $problems = [];

        if (preg_match('/[\r\n]/', $value)) {
            $problems[] = 'line breaks';
        }
        if (str_contains($value, "\t")) {
            $problems[] = 'tabs';
        }
        if (preg_match('/ {5,}/', $value)) {
            $problems[] = 'runs of more than 4 spaces';
        }
        if (mb_strlen($value) > self::MAX_FIXED_LENGTH) {
            $problems[] = 'more than '.self::MAX_FIXED_LENGTH.' characters';
        }

        return $problems;
    }
}
