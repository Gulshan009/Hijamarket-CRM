import { Platform } from 'react-native';
import Constants from 'expo-constants';
import axios from 'axios';
import { API_BASE } from './config';
import { storage, KEYS } from './storage';

/**
 * Lightweight self-hosted analytics. Events are queued and flushed in batches to
 * POST /v1/events (stored in crm_app_events — data stays in your CRM, no third
 * party). Fire-and-forget: analytics never blocks or breaks the UI.
 */
const APP_VERSION = Constants?.expoConfig?.version || '1.0.0';
let queue = [];
let timer = null;

async function flush() {
  if (!queue.length) return;
  const batch = queue.splice(0, 50);
  try {
    const token = await storage.get(KEYS.access);
    await axios.post(`${API_BASE}/events`,
      { events: batch, platform: Platform.OS, app_version: APP_VERSION },
      { timeout: 8000, headers: token ? { Authorization: `Bearer ${token}` } : undefined });
  } catch {
    // drop on failure — analytics is best-effort
  }
}

export function track(event, props) {
  queue.push({ event, props, ts: Date.now() });
  if (!timer) timer = setInterval(flush, 8000);
  if (queue.length >= 20) flush();
}

/** Flush immediately (e.g. before logout / app background). */
export function flushNow() { return flush(); }
