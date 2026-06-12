/**
 * Palette matched to the CRM web portal (_style.php tokens): light canvas,
 * blue accent #2563eb, navy sidebar #1c2444, with the same status colours.
 */
export const colors = {
  bg:       '#f0f2f7',  // CRM --bg
  bg2:      '#ffffff',
  card:     '#ffffff',
  cardAlt:  '#f8fafc',  // CRM --card2
  border:   '#e2e8f0',  // CRM --bor
  borderIn: '#cbd5e1',  // CRM --muted (input borders)
  fg:       '#1e293b',  // CRM --fg
  fg2:      '#64748b',  // CRM --fg2
  fg3:      '#6b7280',  // CRM --fg3
  primary:  '#2563eb',  // CRM --acc (primary buttons + icon tiles)
  primaryDim:'#eaf0fc',
  accent:   '#2563eb',
  accentDim:'#e8effb',
  navy:     '#1c2444',  // CRM sidebar (branding)
  green:    '#059669',  // CRM --green
  greenDim: '#e6f4ef',
  red:      '#dc2626',  // CRM --red
  redDim:   '#fcebeb',
  orange:   '#d97706',  // CRM --ora
  orangeDim:'#fdf1e1',
  purple:   '#7c3aed',  // CRM --pur
  purpleDim:'#f0e9fd',
  sky:      '#0284c7',  // CRM --sky
};

export const radius = { sm: 8, md: 12, lg: 16, pill: 999 };
export const space = { xs: 4, sm: 8, md: 12, lg: 16, xl: 24, xxl: 32 };

/** Per-role accent used in nav + headers. */
export const roleAccent = {
  client: colors.accent,   // blue
  ib:     colors.green,    // green
  admin:  colors.purple,   // purple
};

export const money = (n, currency = 'USD') => {
  const v = Number(n || 0);
  const s = v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return currency === 'USD' ? `$${s}` : `${s} ${currency}`;
};

export const statusColor = (s) => {
  const k = String(s || '').toLowerCase();
  if (['active', 'approved', 'paid', 'ok', 'resolved', 'closed'].includes(k)) return colors.green;
  if (['pending', 'in_progress', 'open'].includes(k)) return colors.orange;
  if (['rejected', 'failed', 'suspended', 'reversed'].includes(k)) return colors.red;
  return colors.fg2;
};
