import { useState, useEffect, useCallback, useRef } from 'react';
import { api } from './api';

/**
 * Tiny request cache + in-flight dedupe shared across screens, so switching
 * tabs (or two components asking for the same data) doesn't refetch every time.
 * Fresh entries (< staleTime) are served instantly; refetch() always bypasses.
 */
const cache = new Map();    // key -> { ts, data }
const inflight = new Map(); // key -> Promise

const DEFAULT_STALE = 15_000;

async function fetchKey(url, params, key) {
  if (inflight.has(key)) return inflight.get(key);
  const p = api.get(url, params)
    .then((data) => { cache.set(key, { ts: Date.now(), data }); return data; })
    .finally(() => inflight.delete(key));
  inflight.set(key, p);
  return p;
}

/** Invalidate cache entries whose key contains `substr` (call after mutations). */
export function invalidate(substr) {
  for (const k of cache.keys()) if (k.includes(substr)) cache.delete(k);
}

export function useFetch(url, params, { staleTime = DEFAULT_STALE } = {}) {
  const key = url + '?' + JSON.stringify(params || {});
  const cached = cache.get(key);

  const [data, setData] = useState(cached?.data ?? null);
  const [loading, setLoading] = useState(!cached);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState(null);
  const mounted = useRef(true);

  useEffect(() => () => { mounted.current = false; }, []);

  const run = useCallback(async (mode) => {
    const fresh = cache.get(key);
    if (mode === 'mount' && fresh && Date.now() - fresh.ts < staleTime) {
      setData(fresh.data); setLoading(false); return;
    }
    mode === 'refresh' ? setRefreshing(true) : (fresh ? null : setLoading(true));
    setError(null);
    try {
      const d = mode === 'refresh' ? await api.get(url, params) : await fetchKey(url, params, key);
      if (mode === 'refresh') cache.set(key, { ts: Date.now(), data: d });
      if (mounted.current) setData(d);
    } catch (e) {
      if (mounted.current) setError(e.message || 'Failed to load');
    } finally {
      if (mounted.current) { setLoading(false); setRefreshing(false); }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, staleTime]);

  useEffect(() => { run('mount'); }, [run]);

  return { data, loading, refreshing, error, refetch: () => run('refresh') };
}
