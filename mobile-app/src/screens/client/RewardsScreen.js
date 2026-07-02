import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Loader, Empty, ErrorState, Badge } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Loyalty points, tier progress, and a redeemable rewards catalog. */
export default function RewardsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: loyalty, loading, error, refreshing, refetch } = useFetch('/client/loyalty');
  const { data: rewards, refetch: refetchRewards } = useFetch('/client/rewards');

  if (loading) return <Loader text="Loading rewards…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  const balance = loyalty?.balance ?? 0;
  const pct = loyalty?.points_to_next != null && loyalty?.earned != null
    ? Math.min(100, Math.round((loyalty.earned / (loyalty.earned + loyalty.points_to_next)) * 100)) : 100;

  async function redeem(r) {
    const go = async () => {
      try { const res = await api.post(`/client/rewards/${r.id}/redeem`, {}); invalidate('/client/loyalty'); refetch(); refetchRewards();
        msg(res?.message || 'Redeemed'); }
      catch (e) { msg(e.message || 'Could not redeem'); }
    };
    if (balance < r.cost_points) { msg('You need more points for this reward.'); return; }
    if (Platform.OS === 'web') { if (window.confirm(`Redeem "${r.title}" for ${r.cost_points} points?`)) go(); }
    else Alert.alert('Redeem', `Redeem "${r.title}" for ${r.cost_points} points?`, [{ text: 'Cancel' }, { text: 'Redeem', onPress: go }]);
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}>
        <View style={st.hero}>
          <Text style={st.heroLbl}>Loyalty points</Text>
          <Text style={st.heroVal}>{balance.toLocaleString()}</Text>
          <View style={st.tierRow}>
            <Badge label={loyalty?.tier || 'Bronze'} tone="#fff" />
            {loyalty?.next_tier ? <Text style={st.toNext}>{loyalty.points_to_next} pts to {loyalty.next_tier}</Text> : <Text style={st.toNext}>Top tier reached</Text>}
          </View>
          <View style={st.track}><View style={[st.fill, { width: `${pct}%` }]} /></View>
        </View>

        <Text style={st.section}>Redeem Rewards</Text>
        {(rewards || []).length === 0 ? (
          <View style={st.emptyCard}><Empty icon="🎁" text="No rewards available yet" /></View>
        ) : (rewards || []).map((r) => {
          const can = balance >= r.cost_points;
          return (
            <View key={r.id} style={st.reward}>
              <View style={{ flex: 1 }}>
                <Text style={st.rTitle}>{r.title}</Text>
                {r.description ? <Text style={st.rDesc}>{r.description}</Text> : null}
                <Text style={st.rCost}>{r.cost_points.toLocaleString()} pts</Text>
              </View>
              <TouchableOpacity disabled={!can} onPress={() => redeem(r)} activeOpacity={0.85}
                style={[st.redeem, { backgroundColor: can ? colors.primary : colors.cardAlt }]}>
                <Text style={[st.redeemTxt, { color: can ? '#04140F' : colors.fg3 }]}>{can ? 'Redeem' : 'Locked'}</Text>
              </TouchableOpacity>
            </View>
          );
        })}

        {(loyalty?.redemptions || []).length > 0 ? (
          <>
            <Text style={st.section}>Your Redemptions</Text>
            <View style={st.card}>
              {loyalty.redemptions.map((x, i) => (
                <View key={x.id} style={[st.histRow, i < loyalty.redemptions.length - 1 && st.divider]}>
                  <Text style={st.histTitle}>{x.title}</Text>
                  <Badge label={x.status} />
                </View>
              ))}
            </View>
          </>
        ) : null}
      </ScrollView>
    </SafeAreaView>
  );
}

function msg(m) { Platform.OS === 'web' ? window.alert(m) : Alert.alert('Rewards', m); }

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  hero: { backgroundColor: colors.navy, borderRadius: radius.lg, padding: space.lg },
  heroLbl: { color: '#9fb0cc', fontSize: 12, fontWeight: '600' },
  heroVal: { color: '#fff', fontSize: 34, fontWeight: '900', marginTop: 2 },
  tierRow: { flexDirection: 'row', alignItems: 'center', gap: 12, marginTop: 8 },
  toNext: { color: '#cdd6e6', fontSize: 12 },
  track: { height: 8, borderRadius: 4, backgroundColor: '#ffffff22', marginTop: 12, overflow: 'hidden' },
  fill: { height: 8, borderRadius: 4, backgroundColor: colors.green },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  reward: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  rTitle: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  rDesc: { color: colors.fg2, fontSize: 12, marginTop: 3 },
  rCost: { color: colors.accent, fontWeight: '800', fontSize: 13, marginTop: 6 },
  redeem: { paddingHorizontal: 18, paddingVertical: 10, borderRadius: radius.md },
  redeemTxt: { fontWeight: '700', fontSize: 13 },
  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.lg },
  histRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingVertical: 12 },
  divider: { borderBottomWidth: 1, borderBottomColor: colors.border },
  histTitle: { color: colors.fg, fontSize: 14, fontWeight: '600' },
});
