import React, { useState, useEffect, useCallback, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, ActivityIndicator } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { api } from '../../api';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const TF = [
  { key: '1d', label: '1D', days: 1, count: 96 },
  { key: '1w', label: '1W', days: 7, count: 120 },
  { key: '1m', label: '1M', days: 30, count: 120 },
  { key: '3m', label: '3M', days: 90, count: 120 },
];
const tickVal = (t, ...k) => { for (const x of k) if (t && t[x] != null) return Number(t[x]); return null; };
const barVal = (b, ...k) => { for (const x of k) if (b && b[x] != null) return Number(b[x]); return 0; };

/** Instrument detail: live quote, candlestick chart, contract specs, quick trade. */
export default function InstrumentDetailScreen({ route, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const symbol = (route.params?.symbol || 'EURUSD').toUpperCase();
  const { data: detail } = useFetch(`/client/symbols/${encodeURIComponent(symbol)}`);
  const [tf, setTf] = useState('1m');
  const [bars, setBars] = useState(null);
  const [tick, setTick] = useState(null);
  const [ind, setInd] = useState({ sma: true, ema: false });
  const [sel, setSel] = useState(null); // tapped bar for the OHLC readout

  const cfg = TF.find((t) => t.key === tf);

  useEffect(() => {
    let alive = true;
    setBars(null);
    api.get(`/client/symbols/${encodeURIComponent(symbol)}/bars`, { count: cfg.count, days: cfg.days })
      .then((d) => { if (alive) setBars(d?.bars || []); })
      .catch(() => { if (alive) setBars([]); });
    return () => { alive = false; };
  }, [symbol, tf, cfg.count, cfg.days]);

  const poll = useCallback(async () => {
    try { setTick(await api.get(`/client/symbols/${encodeURIComponent(symbol)}/tick`)); } catch { /* keep */ }
  }, [symbol]);
  useEffect(() => { poll(); const id = setInterval(poll, 2500); return () => clearInterval(id); }, [poll]);

  const spec = detail?.symbol || {};
  const digits = Number(spec.digits ?? spec.Digits ?? 5);
  const bid = tickVal(tick, 'bid', 'Bid');
  const ask = tickVal(tick, 'ask', 'Ask');
  const fmt = (n) => (n == null || isNaN(n) ? '—' : Number(n).toFixed(digits));

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}>
        {/* Quote header */}
        <View style={st.head}>
          <View>
            <Text style={st.sym}>{symbol}</Text>
            <Text style={st.desc}>{spec.description || spec.Description || spec.path || ' '}</Text>
          </View>
          <View style={{ alignItems: 'flex-end' }}>
            <Text style={st.mid}>{fmt(((bid || 0) + (ask || 0)) / 2 || null)}</Text>
            <Text style={st.spread}>Bid {fmt(bid)} · Ask {fmt(ask)}</Text>
          </View>
        </View>

        {/* Timeframe pills */}
        <View style={st.tfRow}>
          {TF.map((t) => {
            const on = t.key === tf;
            return (
              <TouchableOpacity key={t.key} onPress={() => setTf(t.key)} activeOpacity={0.85}
                style={[st.tf, on ? st.tfOn : st.tfOff]}>
                <Text style={[st.tfTxt, { color: on ? '#04140F' : colors.fg2 }]}>{t.label}</Text>
              </TouchableOpacity>
            );
          })}
        </View>

        {/* Candlestick chart */}
        <View style={st.chartCard}>
          {bars == null ? (
            <View style={st.chartEmpty}><ActivityIndicator color={colors.primary} /></View>
          ) : bars.length === 0 ? (
            <View style={st.chartEmpty}>
              <Feather name="bar-chart-2" size={28} color={colors.fg3} />
              <Text style={st.emptyTxt}>No chart data for this range</Text>
              <Text style={st.emptyHint}>Markets may be closed, or the server has no bars yet.</Text>
            </View>
          ) : (
            <>
              <View style={st.indRow}>
                <IndChip label="SMA 20" color={colors.accent} on={ind.sma} onPress={() => setInd((s) => ({ ...s, sma: !s.sma }))} />
                <IndChip label="EMA 50" color={colors.purple} on={ind.ema} onPress={() => setInd((s) => ({ ...s, ema: !s.ema }))} />
                {sel ? (
                  <Text style={st.ohlc} numberOfLines={1}>
                    O{sel.o.toFixed(digits)} H{sel.h.toFixed(digits)} L{sel.l.toFixed(digits)} C{sel.c.toFixed(digits)}
                  </Text>
                ) : null}
              </View>
              <Candles bars={bars} digits={digits} indicators={ind} onSelect={setSel} />
            </>
          )}
        </View>

        {/* Trade buttons */}
        <View style={st.tradeRow}>
          <TouchableOpacity activeOpacity={0.85} style={[st.tradeBtn, { backgroundColor: colors.red }]}
            onPress={() => navigation.navigate('TradeTerminal', { symbol })}>
            <Text style={st.tradeTxt}>SELL</Text><Text style={st.tradePx}>{fmt(bid)}</Text>
          </TouchableOpacity>
          <TouchableOpacity activeOpacity={0.85} style={[st.tradeBtn, { backgroundColor: colors.green }]}
            onPress={() => navigation.navigate('TradeTerminal', { symbol })}>
            <Text style={st.tradeTxt}>BUY</Text><Text style={st.tradePx}>{fmt(ask)}</Text>
          </TouchableOpacity>
        </View>

        <View style={st.actRow}>
          <Action icon="bell" label="Set Alert" onPress={() => navigation.navigate('Alerts', { symbol })} />
          <Action icon="percent" label="Calculator" onPress={() => navigation.navigate('Calculators', { symbol })} />
          <Action icon="maximize-2" label="Advanced" onPress={() => navigation.navigate('TradingView', { symbol })} />
        </View>

        {/* Specs */}
        <Text style={st.section}>Contract Specifications</Text>
        <View style={st.specCard}>
          <Spec k="Symbol" v={spec.name || symbol} />
          <Spec k="Description" v={spec.description || spec.Description || '—'} />
          <Spec k="Base / Profit" v={`${spec.currencyBase || spec.CurrencyBase || '—'} / ${spec.currencyProfit || spec.CurrencyProfit || '—'}`} />
          <Spec k="Digits" v={String(digits)} />
          <Spec k="Contract size" v={String(spec.contractSize ?? spec.ContractSize ?? '—')} />
          <Spec k="Min / Max volume" v={`${spec.volumeMin ?? spec.VolumeMin ?? '—'} / ${spec.volumeMax ?? spec.VolumeMax ?? '—'}`} />
          <Spec k="Volume step" v={String(spec.volumeStep ?? spec.VolumeStep ?? '—')} />
          <Spec k="Typical spread" v={String(spec.spreadBalance ?? spec.SpreadBalance ?? '—')} last />
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}

/** Simple moving average over close prices (null until enough samples). */
function sma(closes, period) {
  const out = new Array(closes.length).fill(null);
  let sum = 0;
  for (let i = 0; i < closes.length; i++) {
    sum += closes[i];
    if (i >= period) sum -= closes[i - period];
    if (i >= period - 1) out[i] = sum / period;
  }
  return out;
}
/** Exponential moving average over close prices. */
function ema(closes, period) {
  const out = new Array(closes.length).fill(null);
  const k = 2 / (period + 1);
  let prev = null;
  for (let i = 0; i < closes.length; i++) {
    prev = prev == null ? closes[i] : closes[i] * k + prev * (1 - k);
    if (i >= period - 1) out[i] = prev;
  }
  return out;
}

/** Pure-View candlestick renderer with MA dot overlays + tap-to-inspect. No SVG dep. */
function Candles({ bars, digits, indicators = {}, onSelect }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const H = 200;
  const data = bars.slice(-60);
  const highs = data.map((b) => barVal(b, 'high', 'High'));
  const lows = data.map((b) => barVal(b, 'low', 'Low'));
  const closes = data.map((b) => barVal(b, 'close', 'Close'));
  const hi = Math.max(...highs), lo = Math.min(...lows);
  const range = hi - lo || 1;
  const y = (v) => H - ((v - lo) / range) * H;
  const gap = 2;

  const smaLine = indicators.sma ? sma(closes, Math.min(20, data.length)) : null;
  const emaLine = indicators.ema ? ema(closes, Math.min(50, data.length)) : null;

  return (
    <View>
      <View style={{ height: H, flexDirection: 'row', alignItems: 'flex-start' }}>
        {data.map((b, i) => {
          const o = barVal(b, 'open', 'Open'), c = barVal(b, 'close', 'Close');
          const h = barVal(b, 'high', 'High'), l = barVal(b, 'low', 'Low');
          const up = c >= o;
          const col = up ? colors.green : colors.red;
          const bodyTop = y(Math.max(o, c));
          const bodyH = Math.max(1, Math.abs(y(o) - y(c)));
          const wickTop = y(h);
          const wickH = Math.max(1, y(l) - y(h));
          return (
            <TouchableOpacity key={i} activeOpacity={0.6} onPress={() => onSelect?.({ o, h, l, c })}
              style={{ flex: 1, marginHorizontal: gap / 2, height: H }}>
              <View style={{ position: 'absolute', left: '50%', width: 1, top: wickTop, height: wickH, backgroundColor: col }} />
              <View style={{ position: 'absolute', left: 1, right: 1, top: bodyTop, height: bodyH, backgroundColor: col, borderRadius: 1 }} />
              {smaLine && smaLine[i] != null ? (
                <View style={[st.maDot, { top: y(smaLine[i]) - 1.5, backgroundColor: colors.accent }]} />
              ) : null}
              {emaLine && emaLine[i] != null ? (
                <View style={[st.maDot, { top: y(emaLine[i]) - 1.5, backgroundColor: colors.purple }]} />
              ) : null}
            </TouchableOpacity>
          );
        })}
      </View>
      <View style={st.axis}>
        <Text style={st.axisTxt}>L {lo.toFixed(digits)}</Text>
        <Text style={st.axisTxt}>{data.length} bars · tap a candle</Text>
        <Text style={st.axisTxt}>H {hi.toFixed(digits)}</Text>
      </View>
    </View>
  );
}

function IndChip({ label, color, on, onPress }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <TouchableOpacity onPress={onPress} activeOpacity={0.8}
      style={[st.indChip, { borderColor: on ? color : colors.border, backgroundColor: on ? color + '14' : colors.cardSolid }]}>
      <View style={[st.indDot, { backgroundColor: on ? color : colors.fg3 }]} />
      <Text style={[st.indTxt, { color: on ? color : colors.fg2 }]}>{label}</Text>
    </TouchableOpacity>
  );
}

function Spec({ k, v, last }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[st.spec, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <Text style={st.specK}>{k}</Text>
      <Text style={st.specV} numberOfLines={1}>{v}</Text>
    </View>
  );
}

function Action({ icon, label, onPress }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <TouchableOpacity style={st.action} onPress={onPress} activeOpacity={0.8}>
      <Feather name={icon} size={18} color={colors.accent} />
      <Text style={st.actionTxt}>{label}</Text>
    </TouchableOpacity>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  head: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' },
  sym: { color: colors.fg, fontSize: 24, fontWeight: '900', letterSpacing: 0.5 },
  desc: { color: colors.fg2, fontSize: 12, marginTop: 2, maxWidth: 180 },
  mid: { color: colors.fg, fontSize: 22, fontWeight: '800', fontVariant: ['tabular-nums'] },
  spread: { color: colors.fg2, fontSize: 12, marginTop: 2, fontVariant: ['tabular-nums'] },

  tfRow: { flexDirection: 'row', gap: 8, marginTop: space.lg },
  tf: { paddingHorizontal: 16, paddingVertical: 8, borderRadius: radius.pill, borderWidth: 1 },
  tfOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  tfOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  tfTxt: { fontWeight: '700', fontSize: 13 },

  chartCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md, marginTop: space.md },
  chartEmpty: { height: 200, alignItems: 'center', justifyContent: 'center' },
  emptyTxt: { color: colors.fg2, fontSize: 13, fontWeight: '600', marginTop: 8 },
  emptyHint: { color: colors.fg3, fontSize: 11, marginTop: 4 },
  axis: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 8, paddingTop: 8, borderTopWidth: 1, borderTopColor: colors.border },
  axisTxt: { color: colors.fg3, fontSize: 11, fontVariant: ['tabular-nums'] },
  indRow: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: space.sm },
  indChip: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 10, paddingVertical: 6, borderRadius: radius.pill, borderWidth: 1 },
  indDot: { width: 8, height: 8, borderRadius: 4 },
  indTxt: { fontSize: 11, fontWeight: '700' },
  ohlc: { color: colors.fg2, fontSize: 10, flex: 1, textAlign: 'right', fontVariant: ['tabular-nums'] },
  maDot: { position: 'absolute', left: '50%', width: 3, height: 3, borderRadius: 1.5, marginLeft: -1.5 },

  tradeRow: { flexDirection: 'row', gap: 12, marginTop: space.lg },
  tradeBtn: { flex: 1, borderRadius: radius.md, alignItems: 'center', paddingVertical: 14 },
  tradeTxt: { color: '#fff', fontWeight: '900', fontSize: 15, letterSpacing: 1 },
  tradePx: { color: '#fff', fontSize: 13, fontWeight: '700', marginTop: 2, fontVariant: ['tabular-nums'] },

  actRow: { flexDirection: 'row', gap: 12, marginTop: space.md },
  action: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: 12, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid },
  actionTxt: { color: colors.accent, fontWeight: '700', fontSize: 13 },

  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  specCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.lg },
  spec: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 12 },
  specK: { color: colors.fg2, fontSize: 13 },
  specV: { color: colors.fg, fontSize: 13, fontWeight: '700', maxWidth: '60%' },
});
