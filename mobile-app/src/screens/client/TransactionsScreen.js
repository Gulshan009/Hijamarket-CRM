import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Loader, Badge, Empty } from '../../components/ui';
import { useFetch } from '../../hooks';
import { money, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const ICON = { deposit: '⬇', withdrawal: '⬆', transfer: '↔' };

export default function TransactionsScreen() {
  const { colors } = useTheme();
  const TONE = { deposit: colors.green, withdrawal: colors.orange, transfer: colors.primary };
  const { data, loading, refreshing, refetch } = useFetch('/client/transactions');
  if (loading) return <Loader text="Loading transactions…" />;
  const items = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Transactions</Title>
      {items.length === 0 ? <Empty icon="🧾" text="No transactions yet" /> : null}
      {items.length > 0 && (
        <Card style={{ paddingVertical: 0 }}>
          {items.map((tx, i) => (
            <View key={tx.type + tx.id} style={{
              flexDirection: 'row', alignItems: 'center', paddingVertical: 14,
              borderBottomWidth: i === items.length - 1 ? 0 : 1, borderBottomColor: colors.border,
            }}>
              <View style={{
                width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center',
                backgroundColor: (TONE[tx.type] || colors.fg2) + '22', marginRight: 12,
              }}>
                <Text style={{ fontSize: 16 }}>{ICON[tx.type] || '•'}</Text>
              </View>
              <View style={{ flex: 1 }}>
                <Text style={{ color: colors.fg, fontWeight: '700', textTransform: 'capitalize' }}>{tx.type}</Text>
                <Text style={{ color: colors.fg3, fontSize: 12 }}>{tx.method} · {fmtDate(tx.date)}</Text>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={{ color: TONE[tx.type] || colors.fg, fontWeight: '800' }}>
                  {tx.type === 'withdrawal' ? '-' : '+'}{money(tx.amount, tx.currency)}
                </Text>
                <Badge label={tx.status} />
              </View>
            </View>
          ))}
        </Card>
      )}
    </Screen>
  );
}

function fmtDate(d) {
  if (!d) return '';
  return String(d).slice(0, 16).replace('T', ' ');
}
