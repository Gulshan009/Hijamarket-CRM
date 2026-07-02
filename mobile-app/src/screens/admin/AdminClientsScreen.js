import React, { useState } from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Subtle, Field, Loader, Badge, Empty } from '../../components/ui';
import { useFetch } from '../../hooks';
import { money, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

export default function AdminClientsScreen() {
  const { colors } = useTheme();
  const [q, setQ] = useState('');
  const { data, loading, refreshing, refetch } = useFetch('/admin/clients', { q, limit: 50 });
  const list = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.md }}>Clients</Title>
      <Field placeholder="🔍  Search name, email, phone, login…" value={q} onChangeText={setQ} autoCapitalize="none" />

      {loading ? <Loader /> : null}
      {!loading && list.length === 0 ? <Empty icon="🔎" text="No clients found" /> : null}
      {list.map((c) => (
        <Card key={c.id} style={{ marginBottom: space.sm }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' }}>
            <View style={{ flex: 1 }}>
              <Text style={{ color: colors.fg, fontWeight: '700' }}>{c.name?.trim() || c.email}</Text>
              <Subtle>{c.email}</Subtle>
              <Subtle>{c.country || '—'}{c.mt5_login ? ' · #' + c.mt5_login : ''}</Subtle>
            </View>
            <View style={{ alignItems: 'flex-end', gap: 4 }}>
              <Badge label={c.status} />
              <Text style={{ color: colors.green, fontWeight: '700', fontSize: 13 }}>{money(c.total_deposits_amount)}</Text>
            </View>
          </View>
        </Card>
      ))}
    </Screen>
  );
}
