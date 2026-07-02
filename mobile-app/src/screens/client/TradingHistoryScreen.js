import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Empty } from '../../components/ui';
import { useFetch } from '../../hooks';
import { space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

export default function TradingHistoryScreen({ route }) {
  const { colors } = useTheme();
  const login = route.params?.login;
  const { data, loading, refreshing, refetch } = useFetch(`/client/accounts/${login}/history`, { days: 30 });
  if (loading) return <Loader text="Loading trades…" />;
  const deals = data?.deals || [];
  const s = data?.summary;

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.md }}>Trading History</Title>
      {s ? (
        <Card style={{ marginBottom: space.lg }}>
          <View style={{ flexDirection: 'row' }}>
            <Stat label="Trades" value={s.totalTrades ?? 0} />
            <Stat label="Win rate" value={`${s.winRatePercent ?? 0}%`} accent={colors.green} />
            <Stat label="Net P&L" value={money(s.netProfit)} accent={(s.netProfit ?? 0) >= 0 ? colors.green : colors.red} />
          </View>
        </Card>
      ) : null}

      {deals.length === 0 ? <Empty icon="📊" text="No closed trades in the last 30 days" /> : (
        <Card style={{ paddingVertical: 0 }}>
          {deals.slice(0, 100).map((d, i) => {
            const profit = Number(d.profit ?? d.Profit ?? 0);
            return (
              <View key={(d.deal ?? d.Deal ?? i) + '_' + i} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 12,
                borderBottomWidth: i === Math.min(deals.length, 100) - 1 ? 0 : 1, borderBottomColor: colors.border }}>
                <View style={{ flex: 1 }}>
                  <Text style={{ color: colors.fg, fontWeight: '700' }}>{d.symbol ?? d.Symbol ?? '—'}</Text>
                  <Subtle>{(d.action ?? d.Action ?? '') + ' ' + (d.volume ?? d.Volume ?? '')} · {String(d.time ?? d.Time ?? '').slice(0, 16).replace('T', ' ')}</Subtle>
                </View>
                <Text style={{ color: profit >= 0 ? colors.green : colors.red, fontWeight: '800' }}>{money(profit)}</Text>
              </View>
            );
          })}
        </Card>
      )}
    </Screen>
  );
}

function Stat({ label, value, accent }) {
  const { colors } = useTheme();
  accent = accent ?? colors.fg;
  return (<View style={{ flex: 1 }}><Text style={{ color: colors.fg3, fontSize: 11 }}>{label}</Text><Text style={{ color: accent, fontSize: 16, fontWeight: '800', marginTop: 3 }}>{value}</Text></View>);
}
