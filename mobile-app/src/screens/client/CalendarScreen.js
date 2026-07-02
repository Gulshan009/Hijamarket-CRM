import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Loader, Empty, ErrorState } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const FILTERS = [
  { key: '', label: 'All' },
  { key: 'high', label: 'High' },
  { key: 'medium', label: 'Medium' },
];

const dayLabel = (d) => {
  const dt = new Date(String(d).replace(' ', 'T'));
  return dt.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
};
const timeLabel = (d) => {
  const dt = new Date(String(d).replace(' ', 'T'));
  return dt.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
};

/** Economic calendar grouped by day, filterable by impact. */
export default function CalendarScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const IMPACT = { high: colors.red, medium: colors.orange, low: colors.green };
  const [impact, setImpact] = useState('');
  const { data, loading, error, refreshing, refetch } = useFetch('/client/calendar', { days: 7, impact });
  const list = data || [];

  // Group events by day.
  const groups = {};
  list.forEach((e) => {
    const k = dayLabel(e.event_time);
    (groups[k] = groups[k] || []).push(e);
  });

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <View style={st.filters}>
        {FILTERS.map((f) => {
          const on = f.key === impact;
          return (
            <TouchableOpacity key={f.key} onPress={() => setImpact(f.key)} activeOpacity={0.85}
              style={[st.filter, on ? st.filterOn : st.filterOff]}>
              <Text style={[st.filterTxt, { color: on ? '#04140F' : colors.fg }]}>{f.label}</Text>
            </TouchableOpacity>
          );
        })}
      </View>

      {loading ? <Loader text="Loading calendar…" /> : error ? <ErrorState message={error} onRetry={refetch} /> : (
        <ScrollView
          contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
        >
          {list.length === 0 ? (
            <View style={st.emptyCard}><Empty icon="📅" text="No upcoming events" /></View>
          ) : Object.entries(groups).map(([day, events]) => (
            <View key={day}>
              <Text style={st.day}>{day}</Text>
              <View style={st.card}>
                {events.map((e, i) => (
                  <View key={i} style={[st.row, i < events.length - 1 && st.divider]}>
                    <View style={[st.impact, { backgroundColor: IMPACT[e.impact] || colors.fg3 }]} />
                    <Text style={st.time}>{timeLabel(e.event_time)}</Text>
                    <View style={{ flex: 1, marginLeft: 10 }}>
                      <Text style={st.title} numberOfLines={2}>{e.title}</Text>
                      <Text style={st.cc}>{[e.currency, e.country].filter(Boolean).join(' · ')}</Text>
                    </View>
                    <View style={st.figs}>
                      <Fig label="A" v={e.actual} tone={colors.fg} />
                      <Fig label="F" v={e.forecast} tone={colors.fg2} />
                      <Fig label="P" v={e.previous} tone={colors.fg3} />
                    </View>
                  </View>
                ))}
              </View>
            </View>
          ))}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

function Fig({ label, v, tone }) {
  if (v == null || v === '') return null;
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return <Text style={[st.fig, { color: tone }]}>{label}:{v}</Text>;
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  filters: { flexDirection: 'row', gap: 8, padding: space.lg, paddingBottom: 0 },
  filter: { paddingHorizontal: 16, paddingVertical: 8, borderRadius: radius.pill, borderWidth: 1 },
  filterOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  filterOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  filterTxt: { fontWeight: '700', fontSize: 13 },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  day: { color: colors.fg2, fontSize: 12, fontWeight: '800', textTransform: 'uppercase', letterSpacing: 0.6, marginTop: space.lg, marginBottom: space.sm },
  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.md },
  row: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12 },
  divider: { borderBottomWidth: 1, borderBottomColor: colors.border },
  impact: { width: 6, height: 36, borderRadius: 3 },
  time: { color: colors.fg, fontSize: 12, fontWeight: '700', marginLeft: 8, width: 48, fontVariant: ['tabular-nums'] },
  title: { color: colors.fg, fontSize: 13, fontWeight: '600' },
  cc: { color: colors.fg2, fontSize: 11, marginTop: 2 },
  figs: { alignItems: 'flex-end' },
  fig: { fontSize: 10, fontWeight: '700', fontVariant: ['tabular-nums'] },
});
