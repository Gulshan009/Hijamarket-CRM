import React, { createContext, useContext, useState, useCallback, useEffect, useMemo } from 'react';
import { storage } from './storage';
import { getTheme, THEME_REGISTRY } from './theme';

const STORAGE_KEY = 'fx_theme_mode';

const ThemeContext = createContext(getTheme('dark'));

/** Theme-aware token bundle: { mode, colors, gradients, radius, space, iconSize, roleAccent, money, statusColor }. */
export const useTheme = () => useContext(ThemeContext);

export function ThemeProvider({ children }) {
  const [mode, setModeState] = useState('dark');

  useEffect(() => {
    storage.get(STORAGE_KEY).then((v) => { if (THEME_REGISTRY[v]) setModeState(v); });
  }, []);

  const setMode = useCallback(async (next) => {
    if (!THEME_REGISTRY[next]) return;
    setModeState(next);
    await storage.set(STORAGE_KEY, next);
  }, []);

  const toggleMode = useCallback(() => {
    setModeState((m) => {
      const next = m === 'light' ? 'dark' : 'light';
      storage.set(STORAGE_KEY, next);
      return next;
    });
  }, []);

  const value = useMemo(() => ({ ...getTheme(mode), setMode, toggleMode }), [mode, setMode, toggleMode]);

  return <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>;
}
