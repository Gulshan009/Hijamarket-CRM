/**
 * Premium "matte" theme system — dark (near-black canvas, flat charcoal
 * surfaces) and light (white canvas, flat light-gray surfaces), both with a
 * vibrant orange accent. Inspired by award-winning fintech trading apps.
 *
 * Status/accent hues (green/red/orange/purple/sky/primary) are shared across
 * both themes — only neutral surface/text colors differ.
 */
const shared = {
  primary:   '#FF7A1A',   // vibrant orange accent
  primary2:  '#FF9A4D',   // lighter orange — gradient end
  primaryDim:'rgba(255,122,26,0.16)',
  accent:    '#FF7A1A',
  accentDim: 'rgba(255,122,26,0.16)',
  navy:      '#1c2444',
  green:     '#22C55E',
  greenDim:  'rgba(34,197,94,0.16)',
  red:       '#FF4D5E',
  redDim:    'rgba(255,77,94,0.16)',
  orange:    '#FBBF24',
  orangeDim: 'rgba(251,191,36,0.16)',
  purple:    '#A78BFA',
  purpleDim: 'rgba(167,139,250,0.16)',
  sky:       '#38BDF8',
  skyDim:    'rgba(56,189,248,0.16)',
};

export const darkColors = {
  ...shared,
  bg:        '#000000',  // app canvas — true black
  bg2:       '#161820',  // inputs / deep surfaces
  card:      'rgba(255,255,255,0.035)',   // glass card fill (over BlurView, rarely used now)
  cardSolid: '#17181D',                    // flat matte card surface
  cardAlt:   '#23252C',                    // raised chip / active nav pill
  border:    'rgba(255,255,255,0.06)',
  borderIn:  'rgba(255,255,255,0.12)',
  fg:        '#FFFFFF',
  fg2:       '#9B9CA6',
  fg3:       '#5C5E68',
  glassTint: 'dark',                       // BlurView tint for glass surfaces
  glassFill: 'rgba(255,255,255,0.05)',     // frosted overlay over the blur
  glassBorder: 'rgba(255,255,255,0.14)',
};

export const lightColors = {
  ...shared,
  bg:        '#FFFFFF',  // app canvas — white
  bg2:       '#F2F3F5',  // inputs / deep surfaces
  card:      'rgba(0,0,0,0.025)',          // glass card fill (over BlurView, rarely used now)
  cardSolid: '#F4F4F6',                    // flat light-gray card surface
  cardAlt:   '#EBECEF',                    // raised chip / active nav pill
  border:    'rgba(0,0,0,0.06)',
  borderIn:  'rgba(0,0,0,0.12)',
  fg:        '#0B0B0F',
  fg2:       '#6B6D76',
  fg3:       '#A0A3AC',
  glassTint: 'light',                      // BlurView tint for glass surfaces
  glassFill: 'rgba(255,255,255,0.55)',     // frosted overlay over the blur
  glassBorder: 'rgba(255,255,255,0.7)',
};

/** Gradient stop pairs for premium buttons / icon tiles / glows. */
export const darkGradients = {
  primary: ['#FF8A3D', '#FF6A00'],
  green:   ['#34D399', '#10B981'],
  purple:  ['#A78BFA', '#818CF8'],
  orange:  ['#FBBF24', '#F59E0B'],
  red:     ['#FF6B6B', '#EF4444'],
  dark:    ['#1A1B22', '#0A0A0C'],
  glow:    ['rgba(255,122,26,0.18)', 'rgba(255,122,26,0.0)'],
  screen:  ['#0D0E12', '#000000'],
};

export const lightGradients = {
  ...darkGradients,
  dark:    ['#F7F7F9', '#FFFFFF'],
  glow:    ['rgba(255,122,26,0.10)', 'rgba(255,122,26,0.0)'],
  screen:  ['#FFFFFF', '#FFFFFF'],
};

/** Midnight Emerald — premium dark theme with a deep green-black canvas and emerald accent. */
export const emeraldColors = {
  ...shared,
  primary:   '#10B981',
  primary2:  '#34D399',
  primaryDim:'rgba(16,185,129,0.16)',
  accent:    '#10B981',
  accentDim: 'rgba(16,185,129,0.16)',
  bg:        '#02100A',
  bg2:       '#0B1F16',
  card:      'rgba(16,185,129,0.04)',
  cardSolid: '#0E1F17',
  cardAlt:   '#163023',
  border:    'rgba(16,185,129,0.08)',
  borderIn:  'rgba(16,185,129,0.18)',
  fg:        '#F3FFF9',
  fg2:       '#8FAFA0',
  fg3:       '#4F6A5D',
  glassTint: 'dark',
  glassFill: 'rgba(16,185,129,0.05)',
  glassBorder: 'rgba(16,185,129,0.18)',
};

export const emeraldGradients = {
  ...darkGradients,
  primary: ['#34D399', '#0EA968'],
  dark:    ['#0E1F17', '#02100A'],
  glow:    ['rgba(16,185,129,0.18)', 'rgba(16,185,129,0.0)'],
  screen:  ['#06140E', '#000000'],
};

/** Royal Sapphire — premium dark theme with a deep indigo canvas and electric-blue accent. */
export const sapphireColors = {
  ...shared,
  primary:   '#3B82F6',
  primary2:  '#60A5FA',
  primaryDim:'rgba(59,130,246,0.16)',
  accent:    '#3B82F6',
  accentDim: 'rgba(59,130,246,0.16)',
  bg:        '#03060F',
  bg2:       '#0C1326',
  card:      'rgba(59,130,246,0.04)',
  cardSolid: '#10182E',
  cardAlt:   '#1A2440',
  border:    'rgba(59,130,246,0.08)',
  borderIn:  'rgba(59,130,246,0.18)',
  fg:        '#F3F6FF',
  fg2:       '#8C97B8',
  fg3:       '#4C5670',
  glassTint: 'dark',
  glassFill: 'rgba(59,130,246,0.05)',
  glassBorder: 'rgba(59,130,246,0.18)',
};

export const sapphireGradients = {
  ...darkGradients,
  primary: ['#60A5FA', '#3B82F6'],
  dark:    ['#10182E', '#03060F'],
  glow:    ['rgba(59,130,246,0.18)', 'rgba(59,130,246,0.0)'],
  screen:  ['#070B18', '#000000'],
};

/** Daylight Emerald — premium light theme with a crisp white canvas and emerald accent. */
export const emeraldLightColors = {
  ...shared,
  primary:   '#10B981',
  primary2:  '#34D399',
  primaryDim:'rgba(16,185,129,0.12)',
  accent:    '#0EA968',
  accentDim: 'rgba(16,185,129,0.12)',
  bg:        '#FFFFFF',
  bg2:       '#F1FAF6',
  card:      'rgba(16,185,129,0.03)',
  cardSolid: '#F2FAF6',
  cardAlt:   '#E6F5ED',
  border:    'rgba(16,185,129,0.10)',
  borderIn:  'rgba(16,185,129,0.18)',
  fg:        '#0B1A14',
  fg2:       '#5E7468',
  fg3:       '#9DB4A8',
  glassTint: 'light',
  glassFill: 'rgba(255,255,255,0.55)',
  glassBorder: 'rgba(16,185,129,0.18)',
};

export const emeraldLightGradients = {
  ...darkGradients,
  primary: ['#34D399', '#0EA968'],
  dark:    ['#F0FAF5', '#FFFFFF'],
  glow:    ['rgba(16,185,129,0.12)', 'rgba(16,185,129,0.0)'],
  screen:  ['#FFFFFF', '#FFFFFF'],
};

export const radius = { sm: 10, md: 14, lg: 18, xl: 26, pill: 999 };
export const space = { xs: 4, sm: 8, md: 12, lg: 16, xl: 24, xxl: 32 };

/** Standard icon sizes used across icon tiles, bars and rows. */
export const iconSize = { sm: 16, md: 20, lg: 24, xl: 28, tile: 56, tileSm: 40 };

/** Per-role accent used in nav + headers. Client has no override so it follows the selected theme's accent. */
export const roleAccent = {
  client: null,
  ib:     shared.green,
  admin:  shared.purple,
};

/** Registry of all selectable app themes, keyed by mode id. */
export const THEME_REGISTRY = {
  dark:        { label: 'Midnight',        sub: 'Classic dark, orange accent',  colors: darkColors,     gradients: darkGradients, isLight: false },
  light:       { label: 'Daylight',        sub: 'Clean light surface',          colors: lightColors,    gradients: lightGradients, isLight: true },
  emerald:     { label: 'Midnight Emerald', sub: 'Deep green-black, emerald accent', colors: emeraldColors, gradients: emeraldGradients, isLight: false },
  sapphire:    { label: 'Royal Sapphire',  sub: 'Deep indigo, electric blue accent', colors: sapphireColors, gradients: sapphireGradients, isLight: false },
  emeraldLight:{ label: 'Daylight Emerald', sub: 'Crisp white surface, emerald accent', colors: emeraldLightColors, gradients: emeraldLightGradients, isLight: true },
};

/** List of theme options for theme-picker UI: [{ key, label, sub, colors }]. */
export const THEME_OPTIONS = Object.keys(THEME_REGISTRY).map((key) => ({
  key, label: THEME_REGISTRY[key].label, sub: THEME_REGISTRY[key].sub, colors: THEME_REGISTRY[key].colors,
}));

/** Returns the full token set for a given theme mode (see THEME_REGISTRY). */
export function getTheme(mode) {
  const t = THEME_REGISTRY[mode] || THEME_REGISTRY.dark;
  return { mode, isLight: t.isLight, colors: t.colors, gradients: t.gradients, radius, space, iconSize, roleAccent, money, statusColor };
}

// Backward-compatible static exports (dark theme) for any code not yet
// migrated to useTheme(). New theme-aware code should use useTheme() instead.
export const colors = darkColors;
export const gradients = darkGradients;

export const money = (n, currency = 'USD') => {
  const v = Number(n || 0);
  const s = v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return currency === 'USD' ? `$${s}` : `${s} ${currency}`;
};

export const statusColor = (s) => {
  const k = String(s || '').toLowerCase();
  if (['active', 'approved', 'paid', 'ok', 'resolved', 'closed'].includes(k)) return shared.green;
  if (['pending', 'in_progress', 'open'].includes(k)) return shared.orange;
  if (['rejected', 'failed', 'suspended', 'reversed'].includes(k)) return shared.red;
  return darkColors.fg2;
};
