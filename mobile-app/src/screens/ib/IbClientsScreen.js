import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Badge, Empty } from '../../components/ui';
import { useFetch } from '../../hooks';
import { money, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

export default function IbClientsScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/ib/clients');
  if (loading) return <Loader />;
  const list = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Referred Clients ({list.length})</Title>
      {list.length === 0 ? <Empty icon="👥" text="No referred clients yet" /> : null}
      {list.map((c) => (
        <Card key={c.id} style={{ marginBottom: space.sm }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' }}>
            <View style={{ flex: 1 }}>
              <Text style={{ color: colors.fg, fontWeight: '700' }}>{c.name?.trim() || c.email}</Text>
              <Subtle>{c.email}{c.country ? ' · ' + c.country : ''}</Subtle>
            </View>
            <Badge label={c.status} />
          </View>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', marginTop: 10 }}>
            <Subtle>Deposits: {money(c.total_deposits_amount)}</Subtle>
            <Subtle>KYC: {c.kyc_status}</Subtle>
          </View>
        </Card>
      ))}
    </Screen>
  );
}
