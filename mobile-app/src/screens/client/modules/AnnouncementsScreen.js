import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Empty } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

const clean = (html) => String(html || '').replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();

export default function AnnouncementsScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/client/announcements');
  if (loading) return <Loader />;
  const items = data || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Announcements</Title>
      {items.length === 0 ? <Empty icon="📢" text="No announcements right now" /> : items.map((a) => (
        <Card key={a.id} style={{ marginBottom: space.sm }}>
          <Text style={{ color: colors.fg, fontWeight: '800', fontSize: 15 }}>{a.title}</Text>
          <Subtle style={{ marginTop: 2 }}>{String(a.created_at).slice(0, 10)}</Subtle>
          <Text style={{ color: colors.fg2, fontSize: 14, lineHeight: 21, marginTop: 8 }}>{clean(a.body)}</Text>
        </Card>
      ))}
    </Screen>
  );
}
