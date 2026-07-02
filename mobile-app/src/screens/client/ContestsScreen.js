import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Modal, Platform, Alert, ActivityIndicator } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Button, Loader, Empty, ErrorState, Badge } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

const TYPE_LABEL = { profit_percent: 'Profit %', profit_absolute: 'Profit', lots_traded: 'Lots traded', win_rate: 'Win rate' };

/** Trading contests: browse, join with an account, and view the leaderboard. */
export default function ContestsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/contests');
  const { data: accounts } = useFetch('/client/accounts');
  const [board, setBoard] = useState(null); // { contest, rows }
  const [joining, setJoining] = useState(null); // contest being joined

  if (loading) return <Loader text="Loading contests…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;
  const list = data || [];

  async function openBoard(c) {
    setBoard({ contest: c, rows: null });
    try { const rows = await api.get(`/client/contests/${c.id}/leaderboard`); setBoard({ contest: c, rows }); }
    catch { setBoard({ contest: c, rows: [] }); }
  }

  async function join(c, login) {
    try { const res = await api.post(`/client/contests/${c.id}/join`, { mt5_login: login }); invalidate('/client/contests'); refetch(); setJoining(null);
      msg(res?.message || 'Joined'); }
    catch (e) { msg(e.message || 'Could not join'); }
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}>
        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="🏆" text="No active contests right now" /></View>
        ) : list.map((c) => (
          <View key={c.id} style={st.card}>
            <View style={st.cardTop}>
              <View style={st.trophy}><Feather name="award" size={20} color={colors.orange} /></View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.name}>{c.name}</Text>
                <Text style={st.meta}>{TYPE_LABEL[c.type] || c.type} · {c.players} joined</Text>
              </View>
              <Badge label={c.status} />
            </View>
            {c.description ? <Text style={st.desc} numberOfLines={3}>{c.description}</Text> : null}
            <View style={st.prizeRow}>
              <Feather name="gift" size={15} color={colors.green} />
              <Text style={st.prize}>{c.prize_pool ? `${money(c.prize_pool)} prize pool` : 'Prizes inside'}</Text>
            </View>
            <View style={st.btnRow}>
              <TouchableOpacity style={[st.btn, st.btnGhost]} onPress={() => openBoard(c)} activeOpacity={0.85}>
                <Text style={st.btnGhostTxt}>Leaderboard</Text>
              </TouchableOpacity>
              {c.joined ? (
                <View style={[st.btn, st.btnJoined]}><Feather name="check" size={15} color={colors.green} /><Text style={st.btnJoinedTxt}>Joined</Text></View>
              ) : c.registration_open ? (
                <TouchableOpacity style={[st.btn, st.btnJoin]} onPress={() => setJoining(c)} activeOpacity={0.85}>
                  <Text style={st.btnJoinTxt}>Join</Text>
                </TouchableOpacity>
              ) : (
                <View style={[st.btn, st.btnClosed]}><Text style={st.btnClosedTxt}>Closed</Text></View>
              )}
            </View>
          </View>
        ))}
      </ScrollView>

      {/* Leaderboard sheet */}
      <Modal visible={!!board} transparent animationType="slide" onRequestClose={() => setBoard(null)}>
        <View style={st.backdrop} />
        <View style={[st.sheet, { maxHeight: '80%' }]}>
          <Text style={st.sheetTitle}>{board?.contest?.name}</Text>
          {board?.rows == null ? <ActivityIndicator color={colors.primary} style={{ marginVertical: 24 }} /> : board.rows.length === 0 ? (
            <Empty icon="📊" text="No participants yet" />
          ) : (
            <ScrollView style={{ maxHeight: 420 }}>
              {board.rows.map((r) => (
                <View key={r.rank} style={[st.lbRow, r.is_you && { backgroundColor: colors.accentDim }]}>
                  <Text style={[st.lbRank, r.rank <= 3 && { color: colors.orange }]}>#{r.rank}</Text>
                  <Text style={[st.lbName, r.is_you && { fontWeight: '800', color: colors.accent }]}>{r.name}</Text>
                  <Text style={st.lbScore}>{r.score}</Text>
                </View>
              ))}
            </ScrollView>
          )}
          <Button title="Close" variant="ghost" onPress={() => setBoard(null)} />
        </View>
      </Modal>

      {/* Join sheet — pick an account */}
      <Modal visible={!!joining} transparent animationType="slide" onRequestClose={() => setJoining(null)}>
        <View style={st.backdrop} />
        <View style={st.sheet}>
          <Text style={st.sheetTitle}>Join · {joining?.name}</Text>
          <Text style={st.note}>Select the trading account to enter with{joining?.account_type && joining.account_type !== 'both' ? ` (${joining.account_type} accounts)` : ''}.</Text>
          {(accounts || []).map((a) => (
            <TouchableOpacity key={a.login} style={st.acct} activeOpacity={0.8} onPress={() => join(joining, a.login)}>
              <View style={{ flex: 1 }}>
                <Text style={st.acctLabel}>{a.label} · #{a.login}</Text>
                <Text style={st.acctBal}>{money(a.balance, a.currency)}</Text>
              </View>
              <Feather name="chevron-right" size={18} color={colors.fg3} />
            </TouchableOpacity>
          ))}
          <Button title="Cancel" variant="ghost" onPress={() => setJoining(null)} />
        </View>
      </Modal>
    </SafeAreaView>
  );
}

function msg(m) { Platform.OS === 'web' ? window.alert(m) : Alert.alert('Contests', m); }

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  cardTop: { flexDirection: 'row', alignItems: 'center' },
  trophy: { width: 42, height: 42, borderRadius: 10, backgroundColor: colors.orange + '1f', alignItems: 'center', justifyContent: 'center' },
  name: { color: colors.fg, fontWeight: '800', fontSize: 16 },
  meta: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  desc: { color: colors.fg2, fontSize: 13, marginTop: 10, lineHeight: 18 },
  prizeRow: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 10 },
  prize: { color: colors.fg, fontWeight: '700', fontSize: 13 },
  btnRow: { flexDirection: 'row', gap: 10, marginTop: space.md },
  btn: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 11, borderRadius: radius.md },
  btnGhost: { borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid },
  btnGhostTxt: { color: colors.fg, fontWeight: '700', fontSize: 13 },
  btnJoin: { backgroundColor: colors.primary },
  btnJoinTxt: { color: '#04140F', fontWeight: '700', fontSize: 13 },
  btnJoined: { backgroundColor: colors.greenDim },
  btnJoinedTxt: { color: colors.green, fontWeight: '700', fontSize: 13 },
  btnClosed: { backgroundColor: colors.cardAlt },
  btnClosedTxt: { color: colors.fg3, fontWeight: '700', fontSize: 13 },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginBottom: space.md },
  note: { color: colors.fg2, fontSize: 13, marginBottom: space.md },
  lbRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12, paddingHorizontal: 8, borderRadius: 8, borderBottomWidth: 1, borderBottomColor: colors.border },
  lbRank: { color: colors.fg2, fontWeight: '800', fontSize: 14, width: 44 },
  lbName: { color: colors.fg, fontSize: 14, flex: 1, fontWeight: '600' },
  lbScore: { color: colors.fg, fontSize: 14, fontWeight: '800', fontVariant: ['tabular-nums'] },
  acct: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border },
  acctLabel: { color: colors.fg, fontSize: 15, fontWeight: '700' },
  acctBal: { color: colors.fg2, fontSize: 12, marginTop: 2 },
});
