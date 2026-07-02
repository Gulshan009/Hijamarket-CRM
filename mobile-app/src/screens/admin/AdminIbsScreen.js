import React, { useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet, RefreshControl } from 'react-native';
import { useFetch } from '../../hooks';
import { radius, space, money, statusColor } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { NavyIcon } from '../../components/celestial';
import { Loader, Empty } from '../../components/ui';

export default function AdminIbsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/admin/ibs');
  if (loading) return <Loader />;
  const list = data || [];

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.purple} />}
    >
      <Text style={st.title}>IBs / Partners ({list.length})</Text>
      {list.length === 0 ? <Empty icon="🤝" text="No partners yet" /> : null}
      {list.map((ib) => (
        <View key={ib.id} style={st.card}>
          <NavyIcon name="briefcase" tile={44} size={20} bg={colors.green} />
          <View style={{ flex: 1, marginLeft: 12 }}>
            <Text style={st.name}>{ib.name || ib.email}</Text>
            <Text style={st.sub}>{ib.email}{ib.country ? ' · ' + ib.country : ''}</Text>
            <Text style={st.sub}>Code: {ib.referral_code}</Text>
          </View>
          <View style={{ alignItems: 'flex-end', gap: 6 }}>
            <View style={[st.badge, { backgroundColor: statusColor(ib.status) + '1f' }]}>
              <Text style={[st.badgeTxt, { color: statusColor(ib.status) }]}>{ib.status}</Text>
            </View>
            <Text style={st.comm}>{money(ib.total_commission)}</Text>
          </View>
        </View>
      ))}
    </ScrollView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  title: { color: colors.fg, fontSize: 20, fontWeight: '800', marginBottom: space.md },
  card: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm },
  name: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  sub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  badge: { paddingHorizontal: 10, paddingVertical: 3, borderRadius: radius.pill },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  comm: { color: colors.green, fontWeight: '800', fontSize: 14 },
});
