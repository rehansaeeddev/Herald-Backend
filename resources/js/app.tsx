import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, RouterProvider } from 'react-router';

import { AppLayout } from './layout/AppLayout';
import { ErrorBoundary } from './components/ErrorBoundary';
import Dashboard from './pages/Dashboard';
import Connection from './pages/Connection';
import Inbox from './pages/Inbox';
import Contacts from './pages/Contacts';
import Carts from './pages/Carts';
import Automations from './pages/Automations';
import Campaigns from './pages/Campaigns';
import Segments from './pages/Segments';
import Templates from './pages/Templates';
import Settings from './pages/Settings';
import Wizard from './pages/Wizard';
import NotFound from './pages/NotFound';

/**
 * The Herald embedded app. Shopify loads the shell at "/", Laravel redirects to
 * "/app", and this SPA takes over under the "/app" basename. Every "/app/*" URL
 * (deep links, hard refreshes) is served the same shell by Laravel, so client
 * routing and browser navigation both work.
 */
const router = createBrowserRouter(
    [
        {
            path: '/',
            element: <AppLayout />,
            children: [
                { index: true, element: <Dashboard /> },
                { path: 'connection', element: <Connection /> },
                { path: 'inbox', element: <Inbox /> },
                { path: 'contacts', element: <Contacts /> },
                { path: 'carts', element: <Carts /> },
                { path: 'automations', element: <Automations /> },
                { path: 'campaigns', element: <Campaigns /> },
                { path: 'segments', element: <Segments /> },
                { path: 'templates', element: <Templates /> },
                { path: 'settings', element: <Settings /> },
                { path: 'wizard', element: <Wizard /> },
                // Anything else under /app shows the in-app "not found" page.
                { path: '*', element: <NotFound /> },
            ],
        },
    ],
    { basename: '/app' },
);

const container = document.getElementById('root');
if (container === null) {
    throw new Error('Herald: missing #root element to mount the app.');
}

createRoot(container).render(
    <StrictMode>
        <ErrorBoundary>
            <RouterProvider router={router} />
        </ErrorBoundary>
    </StrictMode>,
);
