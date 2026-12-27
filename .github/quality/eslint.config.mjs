import js from '@eslint/js';
import globals from 'globals';

export default [
    js.configs.recommended,
    {
        files: ['httpdocs/**/*.js'],
        languageOptions: { sourceType: 'script', globals: globals.browser },
    },
    {
        // Classic scripts loaded before the dashboard and settings entry points.
        files: ['httpdocs/ops.js', 'httpdocs/settings.js'],
        languageOptions: {
            globals: {
                beginActionFeedback: 'readonly',
                showActionToast: 'readonly',
                showTappedTitle: 'readonly',
                initTelexEditor: 'readonly',
                normalizeTelexField: 'readonly',
                wrapTelex: 'readonly',
            },
        },
    },
    {
        files: ['httpdocs/ops-notifications.js'],
        languageOptions: { globals: globals.serviceworker },
    },
    {
        files: ['tests/**/*.js'],
        languageOptions: { sourceType: 'commonjs', globals: globals.node },
    },
];
