import { Link } from 'react-router';

export default function Dashboard() {
    return (
        <s-page heading="Dashboard">
            <s-section>
                <s-paragraph>Dashboard — coming in Phase 4 (item 38).</s-paragraph>
            </s-section>
            <s-section heading="Getting started">
                {/* The Setup Wizard is reached from here, not the sidebar nav. */}
                <s-paragraph>
                    New to Herald? <Link to="/wizard">Run the setup wizard</Link>.
                </s-paragraph>
            </s-section>
        </s-page>
    );
}
