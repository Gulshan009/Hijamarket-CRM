import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Loader, Empty, ErrorState } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const WATCH = ['EURUSD', 'GBPUSD', 'USDJPY', 'XAUUSD', 'BTCUSD'];

/** Trade ideas (admin-curated) + technical bias bars per major instrument. */
export default function SignalsScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/signals');
  const { data: sentiment } = useFetch('/client/sentiment', { symbols: WATCH.join(',') });
  const list = data || [];

  if (loading) return <Loader text="Loading signals…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView
        contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
      >
        <Text style={st.section}>Technical Bias</Text>
        <View style={st.card}>
          {(sentiment || []).map((s, i) => (
            <View key={s.symbol} style={[st.sentRow, i < (sentiment.length - 1) && st.divider]}>
              <Text style={st.sentSym}>{s.symbol}</Text>
              <View style={st.bar}>
                <View style={[st.barLong, { flex: s.long_pct }]} />
                <View style={[st.barShort, { flex: 100 - s.long_pct }]} />
              </View>
              <Text style={[st.bias, { color: s.bias === 'bullish' ? colors.green : s.bias === 'bearish' ? colors.red : colors.fg2 }]}>
                {s.bias === 'bullish' ? 'Bull' : s.bias === 'bearish' ? 'Bear' : 'Flat'}
              </Text>
            </View>
          ))}
          {(!sentiment || sentiment.length === 0) ? <Text style={st.muted}>Bias updates during market hours.</Text> : null}
        </View>
        <Text style={st.disclaimer}>Technical bias is derived from price vs. its moving average — not investment advice.</Text>

        <Text style={st.section}>Trade Ideas</Text>
        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="💡" text="No active trade ideas right now" /></View>
        ) : list.map((s) => (
          <View key={s.id} style={st.signal}>
            <View style={st.sigTop}>
              <View style={[st.dir, { backgroundColor: (s.direction === 'buy' ? colors.green : colors.red) + '1f' }]}>
                <Text style={[st.dirTxt, { color: s.direction === 'buy' ? colors.green : colors.red }]}>{s.direction.toUpperCase()}</Text>
              </View>
              <Text style={st.sigSym}>{s.symbol}</Text>
              {s.timeframe ? <Text style={st.tf}>{s.timeframe}</Text> : null}
            </View>
            {s.rationale ? <Text style={st.rationale}>{s.rationale}</Text> : null}
            <View style={st.levels}>
              <Lvl label="Entry" v={s.entry} />
              <Lvl label="SL" v={s.stop_loss} tone={colors.red} />
              <Lvl label="TP" v={s.take_profit} tone={colors.green} />
            </View>
            <TouchableOpacity style={st.trade} activeOpacity={0.8}
              onPress={() => navigation.navigate('TradeTerminal', { symbol: s.symbol })}>
              <Feather name="zap" size={14} color="#04140F" />
              <Text style={st.tradeTxt}>Trade {s.symbol}</Text>
            </TouchableOpacity>
          </View>
        ))}
      </ScrollView>
    </SafeAreaView>
  );
}

function Lvl({ label, v, tone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={{ flex: 1 }}>
      <Text style={st.lvlLbl}>{label}</Text>
      <Text style={[st.lvlVal, tone && { color: tone }]}>{v != null ? v : '—'}</Text>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.lg, marginBottom: space.sm },
  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.md },
  sentRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12, gap: 10 },
  divider: { borderBottomWidth: 1, borderBottomColor: colors.border },
  sentSym: { color: colors.fg, fontWeight: '700', fontSize: 13, width: 64 },
  bar: { flex: 1, height: 8, borderRadius: 4, overflow: 'hidden', flexDirection: 'row', backgroundColor: colors.cardAlt },
  barLong: { backgroundColor: colors.green }, barShort: { backgroundColor: colors.red },
  bias: { fontSize: 12, fontWeight: '800', width: 38, textAlign: 'right' },
  muted: { color: colors.fg2, fontSize: 13, paddingVertical: 16, textAlign: 'center' },
  disclaimer: { color: colors.fg3, fontSize: 11, marginTop: 6, lineHeight: 15 },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  signal: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  sigTop: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  dir: { paddingHorizontal: 10, paddingVertical: 4, borderRadius: 6 },
  dirTxt: { fontWeight: '900', fontSize: 12 },
  sigSym: { color: colors.fg, fontWeight: '800', fontSize: 16, flex: 1 },
  tf: { color: colors.fg2, fontSize: 12, fontWeight: '700' },
  rationale: { color: colors.fg2, fontSize: 13, marginTop: 10, lineHeight: 18 },
  levels: { flexDirection: 'row', marginTop: space.md, borderTopWidth: 1, borderTopColor: colors.border, paddingTop: space.md },
  lvlLbl: { color: colors.fg3, fontSize: 11 },
  lvlVal: { color: colors.fg, fontSize: 14, fontWeight: '700', marginTop: 2, fontVariant: ['tabular-nums'] },
  trade: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: colors.primary, borderRadius: radius.md, paddingVertical: 11, marginTop: space.md },
  tradeTxt: { color: '#04140F', fontWeight: '700', fontSize: 14 },
});
