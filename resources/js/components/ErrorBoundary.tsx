import { Component, type ReactNode } from 'react';

type Props = { children: ReactNode };
type State = { error: Error | null };

/**
 * Top-level error boundary: a render error anywhere in the tree shows a message
 * instead of a blank white iframe (which, inside Shopify admin, is impossible to
 * diagnose). Route-level loader/action errors are handled separately by React
 * Router; this catches the catastrophic render/mount failures.
 */
export class ErrorBoundary extends Component<Props, State> {
    state: State = { error: null };

    static getDerivedStateFromError(error: Error): State {
        return { error };
    }

    componentDidCatch(error: Error): void {
        // Surfaces in the browser console for debugging; no PII involved.
        console.error('Herald UI crashed:', error);
    }

    render(): ReactNode {
        if (this.state.error === null) {
            return this.props.children;
        }

        return (
            <s-page heading="Something went wrong">
                <s-section>
                    <s-banner tone="critical" heading="The app hit an unexpected error">
                        <s-paragraph>
                            Try reloading the page. If it keeps happening, please contact support.
                        </s-paragraph>
                    </s-banner>
                </s-section>
            </s-page>
        );
    }
}
