<?php

namespace Tests\Feature\Commerce;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Shop;
use App\Models\Template;
use App\Services\Commerce\CampaignVariables;
use Tests\TestCase;

/**
 * The campaign variable resolver (item 33c). Pure, in-memory — no DB — so it can
 * exercise every first-name edge case and the ordering guarantee cheaply.
 */
class CampaignVariablesTest extends TestCase
{
    private CampaignVariables $vars;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vars = new CampaignVariables();
    }

    private function contact(?string $name): Contact
    {
        $contact = new Contact();
        $contact->name = $name;

        return $contact;
    }

    private function shop(string $name = 'Demo Store'): Shop
    {
        $shop = new Shop();
        $shop->name = $name;

        return $shop;
    }

    private function campaign(array $mapping, ?string $fallback = 'there'): Campaign
    {
        $campaign = new Campaign();
        $campaign->template_variables = $mapping;
        $campaign->variable_fallback = $fallback;

        return $campaign;
    }

    // ---- first_name edge cases (item 33c #2) --------------------------------

    public function test_first_name_takes_the_first_token(): void
    {
        $this->assertSame('Ali', $this->vars->firstName('Ali Ahmed'));
        $this->assertSame('Ali', $this->vars->firstName('Ali'));
    }

    public function test_first_name_trims_and_collapses_spaces(): void
    {
        $this->assertSame('Ali', $this->vars->firstName('   Ali   Ahmed  '));
    }

    public function test_first_name_is_null_when_there_is_no_real_name(): void
    {
        $this->assertNull($this->vars->firstName(null));
        $this->assertNull($this->vars->firstName(''));
        $this->assertNull($this->vars->firstName('   '));
        $this->assertNull($this->vars->firstName('+92 300 1234567')); // a phone, not a name
        $this->assertNull($this->vars->firstName('923001234567'));
        $this->assertNull($this->vars->firstName('- -'));            // punctuation only
        $this->assertNull($this->vars->firstName('Customer'));       // the app's placeholder
    }

    public function test_first_name_supports_non_latin_letters(): void
    {
        $this->assertSame('صباح', $this->vars->firstName('صباح الخير'));
    }

    // ---- resolution ----------------------------------------------------------

    public function test_resolves_contact_and_fixed_fields(): void
    {
        $campaign = $this->campaign([
            'a' => ['source' => 'contact_field', 'field' => 'first_name'],
            'b' => ['source' => 'contact_field', 'field' => 'full_name'],
            'c' => ['source' => 'contact_field', 'field' => 'shop_name'],
            'd' => ['source' => 'fixed', 'value' => 'EID20'],
        ]);

        $out = $this->vars->resolve($this->shop('Demo Store'), $campaign, $this->contact('Ali Ahmed'), ['a', 'b', 'c', 'd']);

        $this->assertSame(['Ali', 'Ali Ahmed', 'Demo Store', 'EID20'], $out);
    }

    public function test_a_fixed_value_is_identical_for_every_recipient(): void
    {
        $campaign = $this->campaign(['code' => ['source' => 'fixed', 'value' => 'EID20']]);

        $this->assertSame(['EID20'], $this->vars->resolve($this->shop(), $campaign, $this->contact('Ali'), ['code']));
        $this->assertSame(['EID20'], $this->vars->resolve($this->shop(), $campaign, $this->contact('Sara'), ['code']));
    }

    public function test_an_empty_contact_field_uses_the_fallback(): void
    {
        $campaign = $this->campaign(['name' => ['source' => 'contact_field', 'field' => 'first_name']], 'there');

        $this->assertSame(['there'], $this->vars->resolve($this->shop(), $campaign, $this->contact(null), ['name']));
        $this->assertSame(['there'], $this->vars->resolve($this->shop(), $campaign, $this->contact('+92 300 1234567'), ['name']));
    }

    public function test_fallback_defaults_to_there_when_the_campaign_sets_none(): void
    {
        $campaign = $this->campaign(['name' => ['source' => 'contact_field', 'field' => 'first_name']], null);

        $this->assertSame(['there'], $this->vars->resolve($this->shop(), $campaign, $this->contact(''), ['name']));
    }

    // ---- ordering follows send_spec, proven with a synced template (item 33c #4)

    public function test_resolution_order_matches_a_synced_meta_template(): void
    {
        // A template SYNCED from Meta carries positional {{1}}/{{2}}, not our named
        // {{first_name}}. The order we resolve in must be the body order Meta reads,
        // or two values swap silently on the wire.
        $template = new Template();
        $template->components = [['type' => 'BODY', 'text' => 'Hi {{1}}, your code is {{2}}']];
        $bodyVars = $template->send_spec['body_vars'];
        $this->assertSame(['1', '2'], $bodyVars);

        $campaign = $this->campaign([
            '2' => ['source' => 'fixed', 'value' => 'EID20'],                    // declared out of order on purpose
            '1' => ['source' => 'contact_field', 'field' => 'first_name'],
        ]);

        $out = $this->vars->resolve($this->shop(), $campaign, $this->contact('Ali Ahmed'), $bodyVars);

        // Position 1 = the name, position 2 = the code — never swapped by map order.
        $this->assertSame(['Ali', 'EID20'], $out);
    }

    // ---- validation helpers --------------------------------------------------

    public function test_unmapped_vars_lists_only_what_is_missing_in_order(): void
    {
        $unmapped = $this->vars->unmappedVars(['first_name', 'code', 'city'], [
            'first_name' => ['source' => 'contact_field', 'field' => 'first_name'],
            'code' => ['source' => 'fixed', 'value' => ''],   // blank fixed value → not mapped
            // city missing entirely
        ]);

        $this->assertSame(['code', 'city'], $unmapped);
    }

    public function test_fixed_value_problems_name_what_to_remove(): void
    {
        $this->assertSame([], $this->vars->fixedValueProblems('EID20'));
        $this->assertSame(['line breaks'], $this->vars->fixedValueProblems("EID\n20"));
        $this->assertSame(['tabs'], $this->vars->fixedValueProblems("EID\t20"));
        $this->assertSame(['runs of more than 4 spaces'], $this->vars->fixedValueProblems('EID     20'));
        $this->assertSame(['more than 200 characters'], $this->vars->fixedValueProblems(str_repeat('x', 201)));
    }
}
