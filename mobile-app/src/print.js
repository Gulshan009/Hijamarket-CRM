import { Platform } from 'react-native';

/**
 * Optional PDF export via expo-print, lazily loaded so web and any build without
 * the native module stay safe. printHtml() returns true if it handled the
 * request, false if printing isn't available (caller can fall back to Share).
 */
let P = null;
function mod() {
  if (P !== null) return P;
  if (Platform.OS === 'web') { P = false; return P; }
  try { P = require('expo-print'); } catch { P = false; }
  return P;
}

export function canPrint() { return !!mod(); }

/** Render HTML to a PDF and open the system print/share sheet. */
export async function printHtml(html) {
  const m = mod();
  if (!m) return false;
  try {
    if (m.printAsync) { await m.printAsync({ html }); return true; }
  } catch { /* user cancelled or failed */ }
  return false;
}
