import { Platform } from 'react-native';
import { storage, KEYS } from './storage';

/**
 * Biometric (Face ID / fingerprint) unlock. Lazily loads
 * expo-local-authentication so web and any build without the native module stay
 * safe (every function degrades to "unavailable" instead of throwing).
 *
 * Flow: on a normal password login the user can enable biometrics, which stores
 * the refresh token behind the device's secure store; on next launch we prompt
 * for biometrics and, on success, hand that refresh token back so AuthContext
 * can silently re-establish a session.
 */
let LA = null;
function mod() {
  if (LA !== null) return LA;
  if (Platform.OS === 'web') { LA = false; return LA; }
  try { LA = require('expo-local-authentication'); }
  catch { LA = false; }
  return LA;
}

/** True when hardware exists AND at least one biometric is enrolled. */
export async function biometricAvailable() {
  const m = mod();
  if (!m) return false;
  try {
    const has = await m.hasHardwareAsync();
    const enrolled = await m.isEnrolledAsync();
    return !!(has && enrolled);
  } catch { return false; }
}

/** Friendly label for the available method (Face ID / Fingerprint / Biometrics). */
export async function biometricLabel() {
  const m = mod();
  if (!m) return 'Biometrics';
  try {
    const types = await m.supportedAuthenticationTypesAsync();
    if (types?.includes(m.AuthenticationType.FACIAL_RECOGNITION)) return 'Face ID';
    if (types?.includes(m.AuthenticationType.FINGERPRINT)) return 'Fingerprint';
  } catch {}
  return 'Biometrics';
}

/** Run the OS biometric prompt. Returns true on success. */
export async function biometricPrompt(reason = 'Unlock HijaMarket') {
  const m = mod();
  if (!m) return false;
  try {
    const res = await m.authenticateAsync({ promptMessage: reason, disableDeviceFallback: false, cancelLabel: 'Cancel' });
    return !!res?.success;
  } catch { return false; }
}

export async function isBiometricEnabled() {
  return (await storage.get(KEYS.bioEnabled)) === '1';
}

/** Enable after a successful auth: stash the refresh token behind biometrics. */
export async function enableBiometric(refreshToken, role) {
  if (!refreshToken) return false;
  if (!(await biometricAvailable())) return false;
  const ok = await biometricPrompt('Confirm to enable biometric login');
  if (!ok) return false;
  await storage.set(KEYS.bioEnabled, '1');
  await storage.set(KEYS.bioRefresh, refreshToken);
  await storage.set(KEYS.bioRole, role || 'client');
  return true;
}

export async function disableBiometric() {
  await storage.remove(KEYS.bioEnabled);
  await storage.remove(KEYS.bioRefresh);
  await storage.remove(KEYS.bioRole);
}

/** Prompt + return the guarded { refresh_token, role } if the user passes. */
export async function biometricUnlock() {
  if (!(await isBiometricEnabled())) return null;
  if (!(await biometricAvailable())) return null;
  const ok = await biometricPrompt('Unlock HijaMarket');
  if (!ok) return null;
  const refresh_token = await storage.get(KEYS.bioRefresh);
  const role = (await storage.get(KEYS.bioRole)) || 'client';
  return refresh_token ? { refresh_token, role } : null;
}
