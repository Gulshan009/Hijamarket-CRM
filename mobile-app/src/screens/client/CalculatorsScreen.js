import React, { useState, useEffect, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Field } from '../../components/ui';
import { api } from '../../api';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

const TABS = [
  { key: 'margin', label: 'Margin' },
  { key: 'pip', label: 'Pip Value' },
  { key: 'pnl', label: 'Profit / Loss' },
];

/**
 * Trading calculators (margin, pip value, P&L). Pulls live contract specs for
 * the chosen symbol. Results are estimates: pip value / P&L are exact only when
 * the quote currency is USD; cross-currency conversion isn't applied.
 */
export default function CalculatorsScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [symbol, setSymbol] = useState((route.params?.symbol || 'EURUSD').toUpperCase());
  const [spec, setSpec] = useState(null);
  const [tab, setTab] = useState('margin');

  const [volume, setVolume] = useState('1.00');
  const [leverage, setLeverage] = useState('500');
  const [price, setPrice] = useState('');
  const [open, setOpen] = useState('');
  const [close, setClose] = useState('');
  const [side, setSide] = useState('buy');

  useEffect(() => {
    let alive = true;
    api.get(`/client/symbols/${encodeURIComponent(symbol)}`)
      .then((d) => {
        if (!alive) return;
        setSpec(d?.symbol || null);
        const t = d?.tick;
        const mid = t ? ((Number(t.bid || t.Bid || 0) + Number(t.ask || t.Ask || 0)) / 2) : 0;
        if (mid > 0) { setPrice(String(mid)); if (!open) setOpen(String(mid)); }
      })
      .catch(() => { if (alive) setSpec(null); });
    return () => { alive = false; };
  }, [symbol]); // eslint-disable-line react-hooks/exhaustive-deps

  const contract = Number(spec?.contractSize ?? spec?.ContractSize ?? 100000);
  const digits = Number(spec?.digits ?? spec?.Digits ?? 5);
  const pipSize = Math.pow(10, -(digits - 1)); // 0.0001 for 5-digit, 0.01 for 3-digit
  const vol = parseFloat(volume) || 0;
  const lev = parseFloat(leverage) || 1;
  const px = parseFloat(price) || 0;

  const margin = px > 0 && lev > 0 ? (vol * contract * px) / lev : 0;
  const pipValue = vol * contract * pipSize;
  const dir = side === 'buy' ? 1 : -1;
  const pnl = (parseFloat(close) - parseFloat(open)) * dir * contract * vol;
  const pips = open && close ? ((parseFloat(close) - parseFloat(open)) * dir) / pipSize : 0;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Field label="Symbol" value={symbol} onChangeText={(t) => setSymbol(t.toUpperCase())} autoCapitalize="characters" />
        <Text style={st.specLine}>
          Contract {contract.toLocaleString()} · {digits} digits{spec?.currencyProfit || spec?.CurrencyProfit ? ` · quote ${spec.currencyProfit || spec.CurrencyProfit}` : ''}
        </Text>

        <View style={st.tabs}>
          {TABS.map((t) => {
            const on = t.key === tab;
            return (
              <TouchableOpacity key={t.key} onPress={() => setTab(t.key)} activeOpacity={0.85}
                style={[st.tab, on && st.tabOn]}>
                <Text style={[st.tabTxt, { color: on ? colors.fg : colors.fg2 }]}>{t.label}</Text>
              </TouchableOpacity>
            );
          })}
        </View>

        {tab === 'margin' ? (
          <>
            <Field label="Volume (lots)" keyboardType="decimal-pad" value={volume} onChangeText={setVolume} />
            <Field label="Price" keyboardType="decimal-pad" value={price} onChangeText={setPrice} />
            <Field label="Leverage (1:N)" keyboardType="number-pad" value={leverage} onChangeText={setLeverage} />
            <Result label="Required margin" value={money(margin)} hint={`${vol} lots @ 1:${lev}`} />
            <Result label="Notional value" value={money(vol * contract * px)} hint="Position size in quote currency" sub />
          </>
        ) : tab === 'pip' ? (
          <>
            <Field label="Volume (lots)" keyboardType="decimal-pad" value={volume} onChangeText={setVolume} />
            <Result label="Value per pip" value={money(pipValue)} hint={`pip size ${pipSize}`} />
            <Result label="Value per point" value={money(pipValue / 10)} sub />
          </>
        ) : (
          <>
            <View style={st.sideRow}>
              {[['buy', 'Buy', colors.green], ['sell', 'Sell', colors.red]].map(([k, l, c]) => (
                <TouchableOpacity key={k} onPress={() => setSide(k)} activeOpacity={0.85}
                  style={[st.side, { borderColor: side === k ? c : colors.border, backgroundColor: side === k ? c + '14' : colors.cardSolid }]}>
                  <Text style={{ color: side === k ? c : colors.fg2, fontWeight: '800' }}>{l}</Text>
                </TouchableOpacity>
              ))}
            </View>
            <Field label="Volume (lots)" keyboardType="decimal-pad" value={volume} onChangeText={setVolume} />
            <Field label="Open price" keyboardType="decimal-pad" value={open} onChangeText={setOpen} />
            <Field label="Close price" keyboardType="decimal-pad" value={close} onChangeText={setClose} />
            <Result label="Profit / Loss" value={money(pnl)} tone={pnl >= 0 ? colors.green : colors.red} hint={`${pips.toFixed(1)} pips`} />
          </>
        )}

        <Text style={st.disclaimer}>Estimates only. Pip value and P&L are exact when the quote currency is USD; cross-currency conversion and commissions/swaps are not included.</Text>
      </ScrollView>
    </SafeAreaView>
  );
}

function Result({ label, value, hint, tone, sub }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[st.result, sub && { backgroundColor: colors.cardAlt }]}>
      <View>
        <Text style={st.resLabel}>{label}</Text>
        {hint ? <Text style={st.resHint}>{hint}</Text> : null}
      </View>
      <Text style={[st.resValue, tone && { color: tone }]}>{value}</Text>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  specLine: { color: colors.fg2, fontSize: 12, marginTop: -4, marginBottom: space.md },
  tabs: { flexDirection: 'row', backgroundColor: colors.cardAlt, borderRadius: radius.md, padding: 4, marginBottom: space.lg },
  tab: { flex: 1, alignItems: 'center', paddingVertical: 10, borderRadius: radius.sm },
  tabOn: { backgroundColor: colors.cardSolid, shadowColor: '#1f2a44', shadowOpacity: 0.08, shadowRadius: 4, shadowOffset: { width: 0, height: 1 }, elevation: 1 },
  tabTxt: { fontWeight: '700', fontSize: 14 },
  sideRow: { flexDirection: 'row', gap: 12, marginBottom: space.md },
  side: { flex: 1, alignItems: 'center', paddingVertical: 12, borderRadius: radius.md, borderWidth: 1 },
  result: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginTop: space.sm },
  resLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600' },
  resHint: { color: colors.fg3, fontSize: 11, marginTop: 2 },
  resValue: { color: colors.fg, fontSize: 20, fontWeight: '900', fontVariant: ['tabular-nums'] },
  disclaimer: { color: colors.fg3, fontSize: 11, lineHeight: 16, marginTop: space.lg },
});
