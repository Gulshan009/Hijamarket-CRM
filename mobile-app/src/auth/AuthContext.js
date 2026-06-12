import React, { createContext, useContext, useEffect, useState, useCallback } from 'react';
import { http, setAuthExpiredHandler } from '../api';
import { API_BASE } from '../config';
import axios from 'axios';
import { storage, KEYS } from '../storage';
import { registerPushToken, unregisterPushToken } from '../push';
import { setUserContext } from '../sentry';
import { track, flushNow } from '../analytics';
import { biometricUnlock, enableBiometric, disableBiometric, isBiometricEnabled } from '../biometric';

const AuthContext = createContext(null);
export const useAuth = () => useContext(AuthContext);

export function AuthProvider({ children }) {
  const [booting, setBooting] = useState(true);
  const [user, setUser] = useState(null);   // { id, role, name, ... }
  const [role, setRole] = useState(null);
  const pushTokenRef = React.useRef(null);

  const clear = useCallback(async () => {
    await Promise.all([
      storage.remove(KEYS.access),
      storage.remove(KEYS.refresh),
      storage.remove(KEYS.role),
      storage.remove(KEYS.user),
    ]);
    setUser(null);
    setRole(null);
  }, []);

  // Wire token-refresh failures to a full logout
  useEffect(() => { setAuthExpiredHandler(clear); }, [clear]);

  // Restore session on launch
  useEffect(() => {
    (async () => {
      const token = await storage.get(KEYS.access);
      const savedRole = await storage.get(KEYS.role);
      if (token && savedRole) {
        try {
          const { data } = await http.get('/auth/me');
          setUser(data?.data);
          setRole(savedRole);
          registerPushToken().then((tk) => { if (tk) pushTokenRef.current = tk; });
        } catch {
          await clear();
        }
      }
      setBooting(false);
    })();
  }, [clear]);

  /** Step 1: email/username + password. Returns {twofa, challenge} if 2FA required. */
  const login = useCallback(async ({ role: r, email, username, password }) => {
    let data;
    try {
      ({ data } = await axios.post(`${API_BASE}/auth/login`, { role: r, email, username, password }, { timeout: 15000 }));
    } catch (e) {
      if (e.response) {
        // Server responded with an error status — surface its message
        throw new Error(e.response.data?.message || `Login failed (${e.response.status})`);
      }
      throw new Error(`Cannot reach server (${API_BASE.replace(/^https?:\/\//, '').replace(/\/.*/, '')}). Check your connection.`);
    }
    const payload = data?.data || {};
    if (payload.twofa) return { twofa: payload.twofa, challenge: payload.challenge };
    await persist(r, payload);
    return { ok: true };
  }, []);

  /** Step 2 (optional): submit 2FA code against a challenge. */
  const submit2fa = useCallback(async ({ role: r, challenge, code }) => {
    const { data } = await axios.post(`${API_BASE}/auth/2fa`, { challenge, code });
    await persist(r, data?.data || {});
    return { ok: true };
  }, []);

  /** Biometric unlock: exchange the guarded refresh token for a fresh session. */
  const bioLogin = useCallback(async () => {
    const guarded = await biometricUnlock();
    if (!guarded?.refresh_token) return { ok: false };
    const { data } = await axios.post(`${API_BASE}/auth/refresh`, { refresh_token: guarded.refresh_token }, { timeout: 15000 });
    const payload = data?.data || {};
    if (!payload.access_token) throw new Error('Session expired — please sign in with your password.');
    await persist(guarded.role || 'client', payload);
    // refresh token rotates on use; re-arm biometrics with the new one.
    if (payload.refresh_token) await storage.set(KEYS.bioRefresh, payload.refresh_token);
    return { ok: true };
  }, []);

  /** Turn biometric unlock on (stores the current refresh token behind it). */
  const enableBio = useCallback(async () => {
    const rt = await storage.get(KEYS.refresh);
    return enableBiometric(rt, role || 'client');
  }, [role]);

  const disableBio = useCallback(async () => { await disableBiometric(); }, []);

  async function persist(r, payload) {
    await storage.set(KEYS.access, payload.access_token);
    await storage.set(KEYS.refresh, payload.refresh_token);
    await storage.set(KEYS.role, r);
    const u = payload.user || (await http.get('/auth/me')).data?.data;
    await storage.set(KEYS.user, JSON.stringify(u));
    setUser(u);
    setRole(r);
    setUserContext(u);
    track('login_success', { role: r });
    registerPushToken().then((tk) => { if (tk) pushTokenRef.current = tk; });
  }

  const logout = useCallback(async () => {
    track('logout'); await flushNow();
    try { await unregisterPushToken(pushTokenRef.current); } catch {}
    pushTokenRef.current = null;
    try { await http.post('/auth/logout'); } catch {}
    await clear();
  }, [clear]);

  const refreshMe = useCallback(async () => {
    try {
      const { data } = await http.get('/auth/me');
      setUser(data?.data);
    } catch {}
  }, []);

  return (
    <AuthContext.Provider value={{ booting, user, role, login, submit2fa, logout, refreshMe, bioLogin, enableBio, disableBio, isBiometricEnabled }}>
      {children}
    </AuthContext.Provider>
  );
}
