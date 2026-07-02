import React, { useState, useMemo } from 'react';
import {
  View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Modal, Platform, Alert as RNAlert,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader, Empty, ErrorState, Badge } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Price alerts: list active/triggered alerts and create new above/below levels. */
export default function AlertsScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/alerts');
  const [open, setOpen] = useState(false);
  const list = data || [];

  async function remove(id) {
    try { await api.raw.delete(`/client/alerts/${id}`); invalidate('/client/alerts'); refetch(); }
    catch (e) { msg(e.message || 'Could not cancel'); }
  }

  if (loading) return <Loader text="Loading alerts…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView
        contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
      >
        <Button title="New Price Alert" icon="+" onPress={() => setOpen(true)} />

        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="🔔" text="No price alerts yet" /></View>
        ) : list.map((a) => (
          <View key={a.id} style={st.card}>
            <View style={[st.icon, { backgroundColor: (a.condition === 'above' ? colors.green : colors.red) + '1f' }]}>
              <Feather name={a.condition === 'above' ? 'trending-up' : 'trending-down'} size={18}
                color={a.condition === 'above' ? colors.green : colors.red} />
            </View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={st.sym}>{a.symbol}</Text>
              <Text style={st.cond}>{a.condition === 'above' ? 'Rises to' : 'Falls to'} {Number(a.price)}</Text>
              {a.note ? <Text style={st.note}>{a.note}</Text> : null}
            </View>
            <View style={{ alignItems: 'flex-end', gap: 8 }}>
              <Badge label={a.status} />
              {a.status === 'active' ? (
                <TouchableOpacity onPress={() => confirmRemove(a.id, remove)}><Feather name="trash-2" size={18} color={colors.fg3} /></TouchableOpacity>
              ) : null}
            </View>
          </View>
        ))}
      </ScrollView>

      <CreateAlert visible={open} initialSymbol={route.params?.symbol} onClose={() => setOpen(false)}
        onDone={() => { setOpen(false); invalidate('/client/alerts'); refetch(); }} />
    </SafeAreaView>
  );
}

function CreateAlert({ visible, initialSymbol, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [symbol, setSymbol] = useState((initialSymbol || 'EURUSD').toUpperCase());
  const [condition, setCondition] = useState('above');
  const [price, setPrice] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');

  async function submit() {
    setErr('');
    if (!(parseFloat(price) > 0)) { setErr('Enter a target price'); return; }
    setBusy(true);
    try {
      await api.post('/client/alerts', { symbol, condition, price: parseFloat(price), note });
      setPrice(''); setNote(''); onDone();
    } catch (e) { setErr(e.message); } finally { setBusy(false); }
  }

  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>New Price Alert</Text>
        <Field label="Symbol" value={symbol} onChangeText={(t) => setSymbol(t.toUpperCase())} autoCapitalize="characters" />
        <Text style={st.lbl}>Trigger when price</Text>
        <View style={st.condRow}>
          {[['above', 'Rises to', colors.green], ['below', 'Falls to', colors.red]].map(([k, l, c]) => (
            <TouchableOpacity key={k} onPress={() => setCondition(k)} activeOpacity={0.85}
              style={[st.condBtn, { borderColor: condition === k ? c : colors.border, backgroundColor: condition === k ? c + '14' : colors.cardSolid }]}>
              <Text style={{ color: condition === k ? c : colors.fg2, fontWeight: '800' }}>{l}</Text>
            </TouchableOpacity>
          ))}
        </View>
        <Field label="Target price" keyboardType="decimal-pad" value={price} onChangeText={setPrice} />
        <Field label="Note (optional)" value={note} onChangeText={setNote} />
        {err ? <Text style={st.err}>{err}</Text> : null}
        <Button title="Create Alert" loading={busy} onPress={submit} />
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

function msg(m) { Platform.OS === 'web' ? window.alert(m) : RNAlert.alert('Alerts', m); }
function confirmRemove(id, remove) {
  if (Platform.OS === 'web') { if (window.confirm('Cancel this alert?')) remove(id); }
  else RNAlert.alert('Cancel Alert', 'Cancel this price alert?', [{ text: 'No' }, { text: 'Yes', style: 'destructive', onPress: () => remove(id) }]);
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed', marginTop: space.md },
  card: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginTop: space.md },
  icon: { width: 40, height: 40, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  sym: { color: colors.fg, fontWeight: '800', fontSize: 16 },
  cond: { color: colors.fg2, fontSize: 13, marginTop: 2, fontVariant: ['tabular-nums'] },
  note: { color: colors.fg3, fontSize: 12, marginTop: 2 },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 19, fontWeight: '800', marginBottom: space.md },
  lbl: { color: colors.fg2, fontSize: 13, marginBottom: 6, fontWeight: '600' },
  condRow: { flexDirection: 'row', gap: 12, marginBottom: space.md },
  condBtn: { flex: 1, alignItems: 'center', paddingVertical: 12, borderRadius: radius.md, borderWidth: 1 },
  err: { color: colors.red, fontSize: 13, marginBottom: 8, fontWeight: '600' },
});
