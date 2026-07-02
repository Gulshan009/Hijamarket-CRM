import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Linking } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Loader, Empty, ErrorState, Badge } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const LEVELS = [{ k: '', l: 'All' }, { k: 'beginner', l: 'Beginner' }, { k: 'intermediate', l: 'Intermediate' }, { k: 'advanced', l: 'Advanced' }];
const stripHtml = (h) => String(h || '').replace(/<[^>]+>/g, '').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').trim();

/** Academy lesson list, filterable by level. Taps open the lesson detail. */
export default function AcademyScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [level, setLevel] = useState('');
  const { data, loading, error, refreshing, refetch } = useFetch('/client/academy', { level });
  const list = data || [];

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <View style={st.tabs}>
        {LEVELS.map((lv) => {
          const on = lv.k === level;
          return (
            <TouchableOpacity key={lv.k} onPress={() => setLevel(lv.k)} activeOpacity={0.85}
              style={[st.tab, on ? st.tabOn : st.tabOff]}>
              <Text style={[st.tabTxt, { color: on ? '#04140F' : colors.fg }]}>{lv.l}</Text>
            </TouchableOpacity>
          );
        })}
      </View>
      {loading ? <Loader text="Loading lessons…" /> : error ? <ErrorState message={error} onRetry={refetch} /> : (
        <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}>
          {list.length === 0 ? (
            <View style={st.emptyCard}><Empty icon="🎓" text="No lessons yet" /></View>
          ) : list.map((l) => (
            <TouchableOpacity key={l.id} activeOpacity={0.8} style={st.card}
              onPress={() => navigation.navigate('AcademyLesson', { id: l.id, title: l.title })}>
              <View style={[st.icon, { backgroundColor: colors.accentDim }]}>
                <Feather name={l.has_video ? 'play-circle' : 'book-open'} size={20} color={colors.accent} />
              </View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.title}>{l.title}</Text>
                {l.summary ? <Text style={st.summary} numberOfLines={2}>{l.summary}</Text> : null}
                <View style={st.metaRow}>
                  {l.category ? <Text style={st.cat}>{l.category}</Text> : null}
                  <Badge label={l.level} />
                </View>
              </View>
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

/** Lesson detail: video link (if any) + article body. */
export function AcademyLessonScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refetch } = useFetch(`/client/academy/${route.params?.id}`);
  if (loading) return <Loader text="Loading lesson…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;
  const l = data || {};
  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}>
        <Text style={st.lTitle}>{l.title}</Text>
        <View style={st.lMeta}>
          {l.category ? <Text style={st.cat}>{l.category}</Text> : null}
          {l.level ? <Badge label={l.level} /> : null}
        </View>
        {l.media_url ? (
          <TouchableOpacity style={st.video} activeOpacity={0.85} onPress={() => Linking.openURL(l.media_url)}>
            <Feather name="play-circle" size={22} color="#fff" />
            <Text style={st.videoTxt}>Watch video lesson</Text>
          </TouchableOpacity>
        ) : null}
        {l.summary ? <Text style={st.lSummary}>{l.summary}</Text> : null}
        <Text style={st.body}>{stripHtml(l.content)}</Text>
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  tabs: { flexDirection: 'row', gap: 8, padding: space.lg, paddingBottom: 0, flexWrap: 'wrap' },
  tab: { paddingHorizontal: 14, paddingVertical: 7, borderRadius: radius.pill, borderWidth: 1 },
  tabOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  tabOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  tabTxt: { fontWeight: '700', fontSize: 12 },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  card: { flexDirection: 'row', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  icon: { width: 42, height: 42, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  title: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  summary: { color: colors.fg2, fontSize: 12, marginTop: 3, lineHeight: 16 },
  metaRow: { flexDirection: 'row', alignItems: 'center', gap: 10, marginTop: 8 },
  cat: { color: colors.accent, fontSize: 11, fontWeight: '700' },
  lTitle: { color: colors.fg, fontSize: 22, fontWeight: '900' },
  lMeta: { flexDirection: 'row', alignItems: 'center', gap: 10, marginTop: 8 },
  video: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 10, backgroundColor: colors.navy, borderRadius: radius.md, paddingVertical: 16, marginTop: space.lg },
  videoTxt: { color: '#fff', fontWeight: '700', fontSize: 15 },
  lSummary: { color: colors.fg, fontSize: 15, fontWeight: '600', marginTop: space.lg, lineHeight: 21 },
  body: { color: colors.fg2, fontSize: 14, marginTop: space.md, lineHeight: 21 },
});
