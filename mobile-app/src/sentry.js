/**
 * Crash/error reporting hook points — currently NO-OP.
 *
 * The native `@sentry/react-native` module was removed because its Gradle/native
 * integration failed the EAS build while it was inert anyway (no DSN). The
 * ErrorBoundary, App bootstrap and AuthContext still call these functions, so
 * re-enabling Sentry later is a drop-in:
 *
 *   1) npx expo install @sentry/react-native
 *   2) app.json plugins += ["@sentry/react-native", { "autoUpload": false }]   // avoid build-time sourcemap upload
 *   3) set EXPO_PUBLIC_SENTRY_DSN (eas.json env), then replace the bodies below
 *      with Sentry.init / captureException / setUser.
 */
export function initSentry() {}
export function captureException(_err, _context) {}
export function setUserContext(_user) {}
