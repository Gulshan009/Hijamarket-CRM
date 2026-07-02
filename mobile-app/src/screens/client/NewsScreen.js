import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Linking, Image } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Loader, Empty, ErrorState } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const ago = (d) => {
  if (!d) return '';
  const s = Math.max(0, (Date.now() - new Date(d.replace(' ', 'T')).getTime()) / 1000);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)}m ago`;
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
  return `${Math.floor(s / 86400)}d ago`;
};

/** Market news feed (cached server-side from a configured RSS source). */
const TABS = [{ k: '', l: 'All' }, { k: 'news', l: 'News' }, { k: 'analysis', l: 'Analysis' }];

export default function NewsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [cat, setCat] = useState('');
  const { data, loading, error, refreshing, refetch } = useFetch('/client/news', { limit: 40, category: cat });
  const list = data || [];

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <View style={st.tabs}>
        {TABS.map((tb) => {
          const on = tb.k === cat;
          return (
            <TouchableOpacity key={tb.k} onPress={() => setCat(tb.k)} activeOpacity={0.85}
              style={[st.tab, on ? st.tabOn : st.tabOff]}>
              <Text style={[st.tabTxt, { color: on ? '#04140F' : colors.fg }]}>{tb.l}</Text>
            </TouchableOpacity>
          );
        })}
      </View>
      {loading ? <Loader text="Loading market news…" /> : error ? <ErrorState message={error} onRetry={refetch} /> : (
      <ScrollView
        contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
      >
        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="📰" text="No news yet — check back soon" /></View>
        ) : list.map((n, i) => (
          <TouchableOpacity key={i} activeOpacity={0.8} style={st.card}
            onPress={() => n.url && Linking.openURL(n.url)}>
            {n.image_url ? <Image source={{ uri: n.image_url }} style={st.img} /> : null}
            <View style={{ flex: 1 }}>
              <Text style={st.title} numberOfLines={3}>{n.title}</Text>
              {n.summary ? <Text style={st.summary} numberOfLines={2}>{n.summary}</Text> : null}
              <View style={st.metaRow}>
                <Text style={st.source} numberOfLines={1}>{n.source || 'Market News'}</Text>
                <Text style={st.time}>{ago(n.published_at)}</Text>
              </View>
            </View>
          </TouchableOpacity>
        ))}
      </ScrollView>
      )}
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  tabs: { flexDirection: 'row', gap: 8, padding: space.lg, paddingBottom: 0 },
  tab: { paddingHorizontal: 16, paddingVertical: 8, borderRadius: radius.pill, borderWidth: 1 },
  tabOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  tabOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  tabTxt: { fontWeight: '700', fontSize: 13 },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  card: { flexDirection: 'row', gap: 12, backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.md },
  img: { width: 84, height: 84, borderRadius: radius.sm, backgroundColor: colors.cardAlt },
  title: { color: colors.fg, fontSize: 14, fontWeight: '700', lineHeight: 19 },
  summary: { color: colors.fg2, fontSize: 12, marginTop: 4, lineHeight: 16 },
  metaRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginTop: 8 },
  source: { color: colors.accent, fontSize: 11, fontWeight: '700', flex: 1, marginRight: 8 },
  time: { color: colors.fg3, fontSize: 11 },
});
