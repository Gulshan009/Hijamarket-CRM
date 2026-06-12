import axios from 'axios';
import { API_BASE } from './config';
import { storage, KEYS } from './storage';

/**
 * Axios instance with bearer-token injection and transparent refresh.
 * On 401, it tries the refresh token once, replays the request, and on failure
 * fires the registered onAuthExpired callback so the app can log out.
 */
export const http = axios.create({ baseURL: API_BASE, timeout: 15000 });

let onAuthExpired = () => {};
export const setAuthExpiredHandler = (fn) => { onAuthExpired = fn; };

http.interceptors.request.use(async (config) => {
  const token = await storage.get(KEYS.access);
  if (token) config.headers.Authorization = `Bearer ${token}`;
  return config;
});

let refreshing = null;

http.interceptors.response.use(
  (res) => res,
  async (error) => {
    const { response, config } = error;
    if (!response) {
      return Promise.reject(new Error('Network error — check your connection'));
    }
    if (response.status === 401 && !config._retried) {
      config._retried = true;
      try {
        if (!refreshing) {
          const rt = await storage.get(KEYS.refresh);
          if (!rt) throw new Error('no refresh');
          refreshing = axios
            .post(`${API_BASE}/auth/refresh`, { refresh_token: rt })
            .finally(() => { refreshing = null; });
        }
        const { data } = await refreshing;
        const tokens = data?.data || {};
        if (tokens.access_token) {
          await storage.set(KEYS.access, tokens.access_token);
          if (tokens.refresh_token) await storage.set(KEYS.refresh, tokens.refresh_token);
          config.headers.Authorization = `Bearer ${tokens.access_token}`;
          return http(config);
        }
        throw new Error('refresh failed');
      } catch {
        await onAuthExpired();
        return Promise.reject(apiError(response));
      }
    }
    return Promise.reject(apiError(response));
  }
);

function apiError(response) {
  const msg = response?.data?.message || `Request failed (${response?.status})`;
  const err = new Error(msg);
  err.status = response?.status;
  err.errors = response?.data?.errors;
  return err;
}

/** RFC4122-ish v4 id for idempotency keys (no crypto dep needed). */
export function uuid() {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
  });
}

/** Thin helpers returning the `data` payload directly. */
export const api = {
  get: async (url, params) => (await http.get(url, { params })).data?.data,
  /** opts.idempotencyKey → sent as Idempotency-Key so retries/double-taps never double-submit. */
  post: async (url, body, opts = {}) => {
    const headers = opts.idempotencyKey ? { 'Idempotency-Key': opts.idempotencyKey } : undefined;
    // Always send a JSON body (even {}) so IIS sets Content-Length and never 411s.
    return (await http.post(url, body ?? {}, { headers })).data;
  },
  put: async (url, body) => (await http.put(url, body)).data,
  raw: http,
};
