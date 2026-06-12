/**
 * Web stub for push notifications. expo-notifications / expo-device are native
 * modules, so on web we provide no-ops. Metro automatically prefers this
 * `.web.js` file over `push.js` when bundling for web.
 */
export function configureNotifications() {}
export async function registerPushToken() { return null; }
export async function unregisterPushToken() {}
