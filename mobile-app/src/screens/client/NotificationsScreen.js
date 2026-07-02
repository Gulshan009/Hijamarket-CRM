import React from 'react';
import { View, Text, TouchableOpacity } from 'react-native';
import { Screen, Card, Title, Loader, Empty } from '../../components/ui';
import { useFetch } from '../../hooks';
import { api } from '../../api';
import { space } from '../../theme';
import { useTheme } from '../../ThemeContext';

export default function NotificationsScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/client/notifications');
  if (loading) return <Loader />;
  const items = data || [];

  async function markRead(id) {
    try { await api.post(`/client/notifications/${id}/read`); refetch(); } catch {}
  }

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Notifications</Title>
      {items.length === 0 ? <Empty icon="🔔" text="You're all caught up" /> : null}
      {items.map((n) => (
        <TouchableOpacity key={n.id} activeOpacity={0.8} onPress={() => !n.is_read && markRead(n.id)}>
          <Card style={{
            marginBottom: space.sm,
            borderColor: n.is_read ? colors.border : colors.primary + '66',
            backgroundColor: n.is_read ? colors.card : colors.primary + '0e',
          }}>
            <View style={{ flexDirection: 'row', alignItems: 'center' }}>
              {!n.is_read ? <View style={{ width: 8, height: 8, borderRadius: 4, backgroundColor: colors.primary, marginRight: 8 }} /> : null}
              <Text style={{ color: colors.fg, fontWeight: '700', flex: 1 }}>{n.title}</Text>
            </View>
            <Text style={{ color: colors.fg2, fontSize: 13, marginTop: 4 }}>{n.message}</Text>
            <Text style={{ color: colors.fg3, fontSize: 11, marginTop: 6 }}>{String(n.created_at).slice(0, 16).replace('T', ' ')}</Text>
          </Card>
        </TouchableOpacity>
      ))}
    </Screen>
  );
}
