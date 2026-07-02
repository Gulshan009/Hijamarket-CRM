import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Button, Loader, Empty, ErrorState } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { printHtml, canPrint } from '../../print';
import { APP_NAME } from '../../config';

const PERIODS = [{ d: 7, l: '7D' }, { d: 30, l: '30D' }, { d: 90, l: '90D' }, { d: 180, l: '6M' }];
const n = (...keys) => (o) => { for (const k of keys) if (o && o[k] != null) return Number(o[k]); return 0; };
const dProfit = n('profit', 'Profit');
const dVolume = n('volume', 'Volume');

/** Account statement for a period, with optional PDF export. */
export default function StatementScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const login = route.params?.login;
  const [days, setDays] = useState(30);
  const { data, loading, error, refetch } = useFetch(`/client/accounts/${login}/statement`, { days });

  const acc = data?.account || {};
  const deals = (data?.deals || []).filter((d) => dVolume(d) > 0);
  const realized = deals.reduce((s, d) => s + dProfit(d), 0);

  async function exportPdf() {
    const ok = await printHtml(buildHtml(data, deals, days));
    if (!ok) {
      const m = 'PDF export needs a device build with printing support. Take a screenshot for now.';
      window?.alert ? window.alert(m) : null;
    }
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <View style={st.periods}>
        {PERIODS.map((p) => {
          const on = p.d === days;
          return (
            <TouchableOpacity key={p.d} onPress={() => setDays(p.d)} activeOpacity={0.85}
              style={[st.period, on ? st.periodOn : st.periodOff]}>
              <Text style={[st.periodTxt, { color: on ? '#04140F' : colors.fg }]}>{p.l}</Text>
            </TouchableOpacity>
          );
        })}
      </View>

      {loading ? <Loader text="Building statement…" /> : error ? <ErrorState message={error} onRetry={refetch} /> : (
        <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}>
          <View style={st.head}>
            <Text style={st.brand}>{APP_NAME}</Text>
            <Text style={st.period2}>Account #{login} · {data?.from} → {data?.to}</Text>
          </View>

          <View style={st.sumCard}>
            <Sum label="Balance" v={money(acc.balance, acc.currency)} />
            <Sum label="Equity" v={money(acc.equity, acc.currency)} />
            <Sum label="Realized P&L" v={money(realized)} tone={realized >= 0 ? colors.green : colors.red} />
            <Sum label="Closed trades" v={String(deals.length)} last />
          </View>

          {canPrint() ? (
            <Button title="Export as PDF" icon="⤓" onPress={exportPdf} style={{ marginBottom: space.lg }} />
          ) : null}

          <Text style={st.section}>Closed Deals</Text>
          {deals.length === 0 ? (
            <View style={st.emptyCard}><Empty icon="🧾" text="No closed deals in this period" /></View>
          ) : (
            <View style={st.table}>
              <View style={[st.tr, st.trHead]}>
                <Text style={[st.th, { flex: 2 }]}>Symbol</Text>
                <Text style={[st.th, { flex: 1, textAlign: 'right' }]}>Vol</Text>
                <Text style={[st.th, { flex: 1.4, textAlign: 'right' }]}>P&L</Text>
              </View>
              {deals.slice(0, 200).map((d, i) => (
                <View key={i} style={st.tr}>
                  <Text style={[st.td, { flex: 2 }]} numberOfLines={1}>{d.symbol || d.Symbol || '—'}</Text>
                  <Text style={[st.td, { flex: 1, textAlign: 'right' }]}>{dVolume(d)}</Text>
                  <Text style={[st.td, { flex: 1.4, textAlign: 'right', color: dProfit(d) >= 0 ? colors.green : colors.red, fontWeight: '700' }]}>{money(dProfit(d))}</Text>
                </View>
              ))}
            </View>
          )}
          <Text style={st.foot}>Generated {data?.generated ? new Date(data.generated).toLocaleString() : ''}. This statement is for information only.</Text>
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

function Sum({ label, v, tone, last }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[st.sumRow, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <Text style={st.sumLbl}>{label}</Text>
      <Text style={[st.sumVal, tone && { color: tone }]}>{v}</Text>
    </View>
  );
}

function esc(s) { return String(s ?? '').replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c])); }
function buildHtml(data, deals, days) {
  const acc = data?.account || {};
  const realized = deals.reduce((s, d) => s + dProfit(d), 0);
  const rows = deals.slice(0, 300).map((d) =>
    `<tr><td>${esc(d.symbol || d.Symbol || '')}</td><td style="text-align:right">${dVolume(d)}</td><td style="text-align:right">${dProfit(d).toFixed(2)}</td></tr>`).join('');
  return `<html><head><meta charset="utf-8"><style>
    body{font-family:-apple-system,Roboto,Arial,sans-serif;color:#1e293b;padding:24px}
    h1{font-size:20px;margin:0}.muted{color:#64748b;font-size:12px}
    table{width:100%;border-collapse:collapse;margin-top:16px;font-size:12px}
    th,td{padding:6px 8px;border-bottom:1px solid #e2e8f0}th{text-align:left;color:#64748b}
    .cards{display:flex;gap:12px;margin:16px 0}.card{flex:1;border:1px solid #e2e8f0;border-radius:8px;padding:12px}
    .lbl{color:#64748b;font-size:11px}.val{font-size:16px;font-weight:800}
  </style></head><body>
    <h1>${esc(APP_NAME)} — Account Statement</h1>
    <div class="muted">Account #${esc(data?.login)} · ${esc(data?.from)} → ${esc(data?.to)} (${days} days)</div>
    <div class="cards">
      <div class="card"><div class="lbl">Balance</div><div class="val">${(acc.balance ?? 0).toLocaleString?.() ?? acc.balance ?? 0} ${esc(acc.currency || '')}</div></div>
      <div class="card"><div class="lbl">Equity</div><div class="val">${(acc.equity ?? 0).toLocaleString?.() ?? acc.equity ?? 0}</div></div>
      <div class="card"><div class="lbl">Realized P&L</div><div class="val">${realized.toFixed(2)}</div></div>
      <div class="card"><div class="lbl">Closed trades</div><div class="val">${deals.length}</div></div>
    </div>
    <table><thead><tr><th>Symbol</th><th style="text-align:right">Volume</th><th style="text-align:right">P&L</th></tr></thead>
    <tbody>${rows || '<tr><td colspan=3 class="muted">No closed deals</td></tr>'}</tbody></table>
    <p class="muted">Generated ${new Date().toLocaleString()}. For information only.</p>
  </body></html>`;
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  periods: { flexDirection: 'row', gap: 8, padding: space.lg, paddingBottom: 0 },
  period: { flex: 1, alignItems: 'center', paddingVertical: 9, borderRadius: radius.md, borderWidth: 1 },
  periodOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  periodOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  periodTxt: { fontWeight: '700', fontSize: 13 },
  head: { marginBottom: space.md },
  brand: { color: colors.fg, fontSize: 20, fontWeight: '900' },
  period2: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  sumCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.lg, marginBottom: space.lg },
  sumRow: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 12 },
  sumLbl: { color: colors.fg2, fontSize: 13 },
  sumVal: { color: colors.fg, fontSize: 14, fontWeight: '800' },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginBottom: space.sm },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  table: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.md },
  tr: { flexDirection: 'row', paddingVertical: 10, borderBottomWidth: 1, borderBottomColor: colors.border },
  trHead: { borderBottomWidth: 1.5 },
  th: { color: colors.fg2, fontSize: 11, fontWeight: '700' },
  td: { color: colors.fg, fontSize: 12, fontVariant: ['tabular-nums'] },
  foot: { color: colors.fg3, fontSize: 11, marginTop: space.md, lineHeight: 15 },
});
