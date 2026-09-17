import type { DetailedHTMLProps, HTMLAttributes } from 'react';

/**
 * JSX typings for the Shopify web components we render as custom elements —
 * Polaris (<s-*>, from polaris.js) and App Bridge (<ui-*>, from app-bridge.js),
 * both loaded from Shopify's CDN in embedded.blade.php. Attributes are typed
 * loosely (the CDN ships no types); we tighten the ones we lean on.
 */
type CustomElement<T = Record<string, unknown>> = DetailedHTMLProps<
    HTMLAttributes<HTMLElement>,
    HTMLElement
> &
    T;

declare module 'react' {
    namespace JSX {
        interface IntrinsicElements {
            's-page': CustomElement<{ heading?: string }>;
            's-section': CustomElement<{ heading?: string }>;
            's-paragraph': CustomElement;
            's-text': CustomElement;
            's-banner': CustomElement<{ tone?: string; heading?: string }>;
            's-button': CustomElement<{ variant?: string; tone?: string; href?: string }>;
            's-link': CustomElement<{ href?: string }>;
            's-stack': CustomElement<{ gap?: string }>;
            'ui-nav-menu': CustomElement;
            'ui-title-bar': CustomElement<{ title?: string }>;
        }
    }
}

declare global {
    interface Window {
        /** App Bridge's global, present once app-bridge.js has loaded. */
        shopify?: Record<string, unknown>;
    }
}

export {};
