import React, { useMemo } from 'react';
import { View, Text, StyleSheet } from 'react-native';
import { Screen, Card, Title, Loader, Empty } from '../../components/ui';
import { StatCard } from '../../components/celestial';
import { useFetch } from '../../hooks';
import { space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

const pct = (v) => `${Number(v || 0).toFixed(1)}%`;

export default function PerformanceScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const login = route.params?.login;
  const { data, loading, refreshing, refetch } = useFetch(`/client/accounts/${login}/performance`, { days: 90 });
  if (loading) return <Loader text="Crunching your stats…" />;
  const s = data?.stats;
  const curve = data?.equity_curve || [];

  if (!s || s.totalTrades === 0) {
    return <Screen refreshing={refreshing} onRefresh={refetch}><Title style={{ marginBottom: space.lg }}>Performance</Title><Empty icon="📈" text="No closed trades in the last 90 days" /></Screen>;
  }

  // Minimal sparkline from the equity curve points
  const vals = curve.map((p) => Number(p.equity ?? p.value ?? p.y ?? p)).filter((n) => !isNaN(n));
  const min = Math.min(...vals, 0), max = Math.max(...vals, 1);

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.md }}>Performance (90d)</Title>

      {vals.length > 1 ? (
        <Card style={{ marginBottom: space.md }}>
          <Text style={{ color: colors.fg2, fontSize: 13, marginBottom: 8 }}>Equity curve</Text>
          <View style={st.spark}>
            {vals.slice(-40).map((v, i) => {
              const h = max > min ? ((v - min) / (max - min)) * 60 + 4 : 32;
              return <View key={i} style={{ flex: 1, marginHorizontal: 0.5, height: h, backgroundColor: colors.accent, borderRadius: 1, alignSelf: 'flex-end' }} />;
            })}
          </View>
        </Card>
      ) : null}

      <View style={{ flexDirection: 'row', flexWrap: 'wrap', marginHorizontal: -space.xs }}>
        <View style={{ flexDirection: 'row', width: '100%' }}>
          <StatCard icon="hash" label="Total Trades" value={String(s.totalTrades)} sub="Closed" />
          <StatCard icon="percent" label="Win Rate" value={pct(s.winRate)} sub={`${s.winners}W / ${s.losers}L`} accent={colors.green} />
        </View>
        <View style={{ flexDirection: 'row', width: '100%' }}>
          <StatCard icon="award" label="Profit Factor" value={Number(s.profitFactor || 0).toFixed(2)} sub="GP/GL" />
          <StatCard icon="activity" label="Sharpe" value={Number(s.sharpe || 0).toFixed(2)} sub="Risk-adj" accent={colors.purple} />
        </View>
        <View style={{ flexDirection: 'row', width: '100%' }}>
          <StatCard icon="trending-up" label="Avg Win" value={money(s.avgWin)} sub="per trade" accent={colors.green} />
          <StatCard icon="trending-down" label="Avg Loss" value={money(s.avgLoss)} sub="per trade" accent={colors.red} />
        </View>
      </View>
    </Screen>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  spark: { flexDirection: 'row', alignItems: 'flex-end', height: 68 },
});
