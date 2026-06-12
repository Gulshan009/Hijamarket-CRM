import React, { useState, useEffect, useCallback } from 'react';
import {
  View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Modal, Platform, Alert,
} from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Field, Button } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { colors, radius, space } from '../../theme';

const NAMES = {
  EURUSD: 'Euro / US Dollar', GBPUSD: 'British Pound / US Dollar', USDJPY: 'US Dollar / Japanese Yen',
  AUDUSD: 'Australian Dollar / US Dollar', USDCAD: 'US Dollar / Canadian Dollar', USDCHF: 'US Dollar / Swiss Franc',
  NZDUSD: 'New Zealand Dollar / US Dollar', XAUUSD: 'Gold / US Dollar', XAGUSD: 'Silver / US Dollar',
  BTCUSD: 'Bitcoin / US Dollar', ETHUSD: 'Ethereum / US Dollar', USOIL: 'Crude Oil (WTI)',
};
const tickVal = (t, ...keys) => { for (const k of keys) if (t && t[k] != null) return Number(t[k]); return null; };
const fmt = (n) => (n == null || isNaN(n) ? '—' : Number(n).toFixed(n >= 1000 ? 2 : n >= 100 ? 3 : 5));

export default function MarketsScreen({ navigation }) {
  const { data: lists, refetch: refetchLists } = useFetch('/client/watchlists');
  const [list, setList] = useState('Default');
  const { data: wl, refetch: refetchWl } = useFetch('/client/watchlist', { list });
  const symbols = wl?.symbols || [];
  const [quotes, setQuotes] = useState({});
  const [refreshing, setRefreshing] = useState(false);
  const [addOpen, setAddOpen] = useState(false);
  const [newListOpen, setNewListOpen] = useState(false);

  async function createList(name) {
    try { await api.post('/client/watchlists', { name }); invalidate('/client/watchlist'); refetchLists(); setList(name); }
    catch (e) { Platform.OS === 'web' ? window.alert(e.message) : Alert.alert('Watchlist', e.message); }
  }

  const load = useCallback(async () => {
    if (!symbols.length) return;
    try {
      const res = await api.post('/client/ticks', { symbols });
      const map = {};
      (res?.data?.ticks || res?.ticks || []).forEach((t) => {
        const s = (t.symbol || t.Symbol || '').toUpperCase();
        if (s) map[s] = { bid: tickVal(t, 'bid', 'Bid'), ask: tickVal(t, 'ask', 'Ask') };
      });
      setQuotes(map);
    } catch { /* keep last */ }
  }, [symbols.join(',')]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => { load(); const id = setInterval(load, 3000); return () => clearInterval(id); }, [load]);

  const onRefresh = async () => { setRefreshing(true); await Promise.all([refetchLists(), refetchWl(), load()]); setRefreshing(false); };

  async function remove(sym) {
    try { await api.raw.delete(`/client/watchlist/${encodeURIComponent(sym)}?list=${encodeURIComponent(list)}`); invalidate('/client/watchlist'); refetchWl(); }
    catch (e) { Platform.OS === 'web' ? window.alert(e.message) : Alert.alert('Watchlist', e.message); }
  }
  function confirmRemove(sym) {
    if (Platform.OS === 'web') { if (window.confirm(`Remove ${sym}?`)) remove(sym); }
    else Alert.alert('Remove', `Remove ${sym} from your watchlist?`, [{ text: 'Cancel' }, { text: 'Remove', style: 'destructive', onPress: () => remove(sym) }]);
  }

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.accent} />}
    >
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={st.listBar} contentContainerStyle={{ gap: 8, alignItems: 'center' }}>
        {(lists || [{ name: 'Default', count: 0 }]).map((l) => {
          const on = l.name === list;
          return (
            <TouchableOpacity key={l.name} onPress={() => setList(l.name)} activeOpacity={0.85}
              style={[st.listChip, on ? st.listChipOn : st.listChipOff]}>
              <Text style={[st.listChipTxt, { color: on ? '#fff' : colors.fg }]}>{l.name}{l.count ? ` ${l.count}` : ''}</Text>
            </TouchableOpacity>
          );
        })}
        <TouchableOpacity onPress={() => setNewListOpen(true)} style={st.listNew} activeOpacity={0.8}>
          <Feather name="plus" size={15} color={colors.accent} />
        </TouchableOpacity>
      </ScrollView>

      <View style={st.headerRow}>
        <Text style={st.section}>{list}</Text>
        <TouchableOpacity style={st.addBtn} onPress={() => setAddOpen(true)} activeOpacity={0.8}>
          <Feather name="plus" size={16} color="#fff" />
          <Text style={st.addTxt}>Add</Text>
        </TouchableOpacity>
      </View>

      <View style={st.card}>
        {symbols.length === 0 ? (
          <Text style={st.emptyTxt}>Your watchlist is empty — tap Add to track instruments.</Text>
        ) : symbols.map((sym, i) => {
          const q = quotes[sym] || {};
          return (
            <TouchableOpacity
              key={sym}
              activeOpacity={0.7}
              onPress={() => navigation.navigate('InstrumentDetail', { symbol: sym })}
              onLongPress={() => confirmRemove(sym)}
              style={[st.row, i < symbols.length - 1 && st.divider]}
            >
              <View style={st.symBadge}><Text style={st.symBadgeTxt}>{sym.slice(0, 3)}</Text></View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.sym}>{sym}</Text>
                <Text style={st.name}>{NAMES[sym] || 'Instrument'}</Text>
              </View>
              <View style={st.quote}>
                <Text style={[st.px, { color: colors.red }]}>{fmt(q.bid)}</Text>
                <Text style={[st.px, { color: colors.green }]}>{fmt(q.ask)}</Text>
              </View>
              <Feather name="chevron-right" size={18} color={colors.fg3} style={{ marginLeft: 8 }} />
            </TouchableOpacity>
          );
        })}
      </View>
      <Text style={st.hint}>Tap an instrument to view its chart & trade · long-press to remove</Text>

      <AddSymbol visible={addOpen} existing={symbols} list={list} onClose={() => setAddOpen(false)}
        onDone={() => { setAddOpen(false); invalidate('/client/watchlist'); refetchWl(); refetchLists(); }} />
      <NewListModal visible={newListOpen} onClose={() => setNewListOpen(false)}
        onCreate={(name) => { setNewListOpen(false); createList(name); }} />
    </ScrollView>
  );
}

function NewListModal({ visible, onClose, onCreate }) {
  const [name, setName] = useState('');
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>New Watchlist</Text>
        <Field placeholder="List name (e.g. Crypto, Majors)" value={name} onChangeText={setName} maxLength={60} />
        <Button title="Create" onPress={() => name.trim() && onCreate(name.trim())} />
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

const SUGGEST = Object.keys(NAMES);

function AddSymbol({ visible, existing, list, onClose, onDone }) {
  const { data } = useFetch('/client/symbols');
  const [q, setQ] = useState('');
  const all = (data?.symbols || []).map((s) => (typeof s === 'string' ? s : s.symbol || s.name)).filter(Boolean);
  const pool = all.length ? all : SUGGEST;
  const results = pool
    .map((s) => s.toUpperCase())
    .filter((s) => !existing.includes(s) && (q ? s.includes(q.toUpperCase()) : true))
    .slice(0, 60);

  async function add(sym) {
    try { await api.post('/client/watchlist', { symbol: sym, list }); onDone(); }
    catch (e) { Platform.OS === 'web' ? window.alert(e.message) : Alert.alert('Watchlist', e.message); }
  }

  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={[st.sheet, { maxHeight: '82%' }]}>
        <Text style={st.sheetTitle}>Add to Watchlist</Text>
        <Field placeholder="Search symbols…" value={q} onChangeText={setQ} autoCapitalize="characters" />
        <ScrollView style={{ maxHeight: 380 }} keyboardShouldPersistTaps="handled">
          {results.map((s) => (
            <TouchableOpacity key={s} onPress={() => add(s)} style={st.addRow} activeOpacity={0.7}>
              <Text style={st.addRowTxt}>{s}</Text>
              <Feather name="plus-circle" size={20} color={colors.accent} />
            </TouchableOpacity>
          ))}
          {results.length === 0 ? <Text style={st.emptyTxt}>No matches</Text> : null}
        </ScrollView>
        <Button title="Done" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

const st = StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  listBar: { marginBottom: space.md },
  listChip: { paddingHorizontal: 14, paddingVertical: 8, borderRadius: radius.pill, borderWidth: 1 },
  listChipOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  listChipOff: { backgroundColor: '#fff', borderColor: colors.border },
  listChipTxt: { fontWeight: '700', fontSize: 13 },
  listNew: { width: 36, height: 36, borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  headerRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: space.sm },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800' },
  addBtn: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: colors.primary, paddingHorizontal: 14, paddingVertical: 8, borderRadius: radius.pill },
  addTxt: { color: '#fff', fontWeight: '700', fontSize: 13 },
  card: { backgroundColor: '#fff', borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.md },
  row: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14 },
  divider: { borderBottomWidth: 1, borderBottomColor: colors.border },
  symBadge: { width: 40, height: 40, borderRadius: 10, backgroundColor: colors.cardAlt, alignItems: 'center', justifyContent: 'center' },
  symBadgeTxt: { color: colors.fg, fontWeight: '800', fontSize: 12 },
  sym: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  name: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  quote: { alignItems: 'flex-end' },
  px: { fontSize: 13, fontWeight: '700', fontVariant: ['tabular-nums'] },
  hint: { color: colors.fg3, fontSize: 11, textAlign: 'center', marginTop: space.md },
  emptyTxt: { color: colors.fg2, fontSize: 13, paddingVertical: 18, textAlign: 'center' },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(17,24,39,0.45)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 19, fontWeight: '800', marginBottom: space.md },
  addRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border },
  addRowTxt: { color: colors.fg, fontSize: 15, fontWeight: '600' },
});
