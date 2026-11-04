import { createInertiaApp } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import { requestJson } from '@/lib/http';
import { configureEcho } from '@laravel/echo-vue';

configureEcho({
    broadcaster: 'reverb',
    // Echo only reads a csrf meta tag (we have none, and the session token rotates on login),
    // so authorize private channels with the current XSRF-TOKEN cookie on every request.
    authorizer: (channel) => ({
        authorize: (socketId, callback) => {
            void requestJson<{ auth: string; channel_data?: string }>(
                'POST',
                '/broadcasting/auth',
                {
                    socket_id: socketId,
                    channel_name: channel.name,
                },
            ).then((res) =>
                res.ok && res.data
                    ? callback(null, res.data)
                    : callback(
                          new Error(
                              `Channel authorization failed (${res.status})`,
                          ),
                          null,
                      ),
            );
        },
    }),
});

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'Welcome':
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    withApp: (app) => {
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();
