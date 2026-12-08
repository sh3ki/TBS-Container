import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { initializeTheme } from './hooks/use-appearance';
import { router } from '@inertiajs/react';
import { initializeInactivityMonitor } from './utils/inactivityMonitor';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.tsx`,
            import.meta.glob('./pages/**/*.tsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();

// The public queue display is intended for an always-on monitor and must not
// be redirected to login because of inactivity. Authenticated pages retain
// the normal inactivity timeout.
if (window.location.pathname !== '/queue' && window.location.pathname !== '/queue-internal' && !window.location.pathname.startsWith('/sftp')) {
    initializeInactivityMonitor();
}

// Update CSRF token in meta tag whenever Inertia navigates to a new page
// This ensures the token stays fresh after login or any session regeneration
router.on('navigate', (event) => {
    // Get the new CSRF token from page props
    const csrfToken = event.detail.page.props.csrf_token as string;
    
    if (csrfToken && typeof csrfToken === 'string') {
        const metaTag = document.head.querySelector('meta[name="csrf-token"]');
        if (metaTag) {
            metaTag.setAttribute('content', csrfToken);
        }
    }
});

