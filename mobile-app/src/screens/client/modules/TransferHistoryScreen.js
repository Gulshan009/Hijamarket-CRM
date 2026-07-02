import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Loader, Badge, Empty } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { money, space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

export default function TransferHistoryScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/client/transfers');
  if (loading) return <Loader />;
  const items = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Transfer History</Title>
      {items.length === 0 ? <Empty icon="↔" text="No internal transfers yet" /> : (
        <Card style={{ paddingVertical: 0 }}>
          {items.map((t, i) => (
            <View key={t.id} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 14,
              borderBottomWidth: i === items.length - 1 ? 0 : 1, borderBottomColor: colors.border }}>
              <View style={{ flex: 1 }}>
                <Text style={{ color: colors.fg, fontWeight: '700' }}>#{t.from_login} → #{t.to_login}</Text>
                <Text style={{ color: colors.fg3, fontSize: 12, marginTop: 2 }}>{String(t.created_at).slice(0, 16).replace('T', ' ')}</Text>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={{ color: colors.fg, fontWeight: '800' }}>{money(t.amount)}</Text>
                <Badge label={t.status} />
              </View>
            </View>
          ))}
        </Card>
      )}
    </Screen>
  );
}
