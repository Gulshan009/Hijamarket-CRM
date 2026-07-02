import React, { useState } from 'react';
import { View, Text, TouchableOpacity } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Screen, Card, Title, Subtle, Loader, Empty } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

/** Strip simple HTML so article bodies read cleanly in the app. */
const clean = (html) => String(html || '').replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();

export default function HelpScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/meta/help');
  const [open, setOpen] = useState(null);
  if (loading) return <Loader />;
  const articles = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Help Center</Title>
      {articles.length === 0 ? <Empty icon="❓" text="No help articles yet" /> : articles.map((a) => {
        const isOpen = open === a.id;
        return (
          <Card key={a.id} style={{ marginBottom: space.sm }}>
            <TouchableOpacity activeOpacity={0.7} onPress={() => setOpen(isOpen ? null : a.id)}
              style={{ flexDirection: 'row', alignItems: 'center' }}>
              <View style={{ flex: 1 }}>
                {a.category ? <Text style={{ color: colors.accent, fontSize: 11, fontWeight: '700', textTransform: 'uppercase' }}>{a.category}</Text> : null}
                <Text style={{ color: colors.fg, fontWeight: '700', fontSize: 15, marginTop: 2 }}>{a.title}</Text>
              </View>
              <Feather name={isOpen ? 'chevron-up' : 'chevron-down'} size={20} color={colors.fg3} />
            </TouchableOpacity>
            {isOpen ? <Text style={{ color: colors.fg2, fontSize: 14, lineHeight: 21, marginTop: 10 }}>{clean(a.body)}</Text> : null}
          </Card>
        );
      })}
    </Screen>
  );
}
