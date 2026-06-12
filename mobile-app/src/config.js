/**
 * API base URL (includes the /v1 prefix).
 *
 * Production is the DEFAULT so released builds always talk to the live server
 * regardless of build mode. For local development, start Expo with an override:
 *
 *   EXPO_PUBLIC_API_BASE=http://127.0.0.1:8099/v1 npx expo start
 *   (Android emulator: use http://10.0.2.2:8099/v1)
 *
 * The production API lives under /mobile-api on the CRM domain (IIS-routed);
 * /api is reserved for an unrelated service.
 */
export const PROD_API_BASE = 'https://admin.hijamarket.com/mobile-api/v1';

export const API_BASE =
  (typeof process !== 'undefined' && process.env && process.env.EXPO_PUBLIC_API_BASE) || PROD_API_BASE;

/** Host shown on the login screen so the target server is always verifiable. */
export function apiHost() {
  try { return API_BASE.replace(/^https?:\/\//, '').replace(/\/.*$/, ''); }
  catch { return API_BASE; }
}

export const APP_NAME = 'HijaMarket';
