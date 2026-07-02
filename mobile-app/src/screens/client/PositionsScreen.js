import React, { useState, useEffect, useCallback, useMemo } from 'react';
import {
  View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Modal, Platform, Alert,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader, Empty, ErrorState } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

const num = (...keys) => (o) => { for (const k of keys) if (o && o[k] != null) return Number(o[k]); return 0; };
const pProfit = num('profit', 'Profit');
const pVolume = num('volume', 'Volume');
const pTicket = num('ticket', 'Ticket');
const pOpen = num('priceOpen', 'PriceOpen');
const pCur = num('priceCurrent', 'PriceCurrent');
const pSl = num('priceSL', 'PriceSL');
const pTp = num('priceTP', 'PriceTP');
const pSym = (o) => o.symbol || o.Symbol || '';
const pAction = (o) => String(o.action || o.Action || '').toLowerCase();

/** Open positions + pending orders for one account, with live P&L and actions. */
export default function PositionsScreen({ route, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const login = route.params?.login;
  const { data, loading, error, refreshing, refetch } = useFetch(`/client/accounts/${login}/positions`);
  const { data: ordersData, refetch: refetchOrders } = useFetch(`/client/accounts/${login}/orders`);
  const [sheet, setSheet] = useState(null); // { type:'close'|'sltp', pos }

  // Re-poll live P&L every 4s.
  useEffect(() => {
    const id = setInterval(() => { refetch(); }, 4000);
    return () => clearInterval(id);
  }, [refetch]);

  const refreshAll = useCallback(() => { refetch(); refetchOrders(); }, [refetch, refetchOrders]);

  if (loading) return <Loader text="Loading positions…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  const positions = data?.positions || [];
  const orders = ordersData?.orders || [];
  const totals = data?.totals || {};
  const acct = data?.account || {};
  const netColor = (totals.net || 0) >= 0 ? colors.green : colors.red;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView
        contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refreshAll} tintColor={colors.accent} />}
      >
        {/* Summary */}
        <View style={st.hero}>
          <Text style={st.heroLbl}>Floating P&L · #{login}</Text>
          <Text style={[st.heroVal, { color: netColor }]}>{money(totals.net)}</Text>
          <View style={st.heroRow}>
            <Text style={st.heroSub}>Open {totals.open ?? positions.length}</Text>
            <Text style={st.heroSub}>Swap {money(totals.swap)}</Text>
            {acct.equity != null ? <Text style={st.heroSub}>Equity {money(acct.equity, acct.currency)}</Text> : null}
          </View>
        </View>

        <View style={st.tradeBtnRow}>
          <Button title="New Order" icon="+" onPress={() => navigation.navigate('TradeTerminal', { login })} style={{ flex: 1 }} />
          {positions.length > 0 ? (
            <Button title="Close All" variant="danger" onPress={() => confirmCloseAll(login, refreshAll)} style={{ flex: 1 }} />
          ) : null}
        </View>

        <Text style={st.section}>Open Positions ({positions.length})</Text>
        {positions.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="📈" text="No open positions" /></View>
        ) : positions.map((p) => {
          const profit = pProfit(p);
          const isBuy = pAction(p).includes('buy') || pAction(p) === '0';
          return (
            <View key={pTicket(p)} style={st.card}>
              <View style={st.cardTop}>
                <View style={[st.dir, { backgroundColor: (isBuy ? colors.green : colors.red) + '1f' }]}>
                  <Text style={[st.dirTxt, { color: isBuy ? colors.green : colors.red }]}>{isBuy ? 'BUY' : 'SELL'}</Text>
                </View>
                <View style={{ flex: 1, marginLeft: 10 }}>
                  <Text style={st.sym}>{pSym(p)}</Text>
                  <Text style={st.meta}>{pVolume(p)} lots · #{pTicket(p)}</Text>
                </View>
                <Text style={[st.profit, { color: profit >= 0 ? colors.green : colors.red }]}>{money(profit)}</Text>
              </View>
              <View style={st.priceRow}>
                <Px lbl="Open" v={pOpen(p)} />
                <Px lbl="Current" v={pCur(p)} />
                <Px lbl="S/L" v={pSl(p) || '—'} />
                <Px lbl="T/P" v={pTp(p) || '—'} />
              </View>
              <View style={st.actRow}>
                <TouchableOpacity style={st.act} onPress={() => setSheet({ type: 'sltp', pos: p })}>
                  <Feather name="sliders" size={15} color={colors.fg} />
                  <Text style={st.actTxt}>SL / TP</Text>
                </TouchableOpacity>
                <TouchableOpacity style={[st.act, st.actClose]} onPress={() => setSheet({ type: 'close', pos: p })}>
                  <Feather name="x-circle" size={15} color={colors.red} />
                  <Text style={[st.actTxt, { color: colors.red }]}>Close</Text>
                </TouchableOpacity>
              </View>
            </View>
          );
        })}

        {orders.length > 0 ? (
          <>
            <Text style={st.section}>Pending Orders ({orders.length})</Text>
            {orders.map((o) => (
              <View key={pTicket(o)} style={st.card}>
                <View style={st.cardTop}>
                  <View style={[st.dir, { backgroundColor: colors.orange + '1f' }]}>
                    <Feather name="clock" size={15} color={colors.orange} />
                  </View>
                  <View style={{ flex: 1, marginLeft: 10 }}>
                    <Text style={st.sym}>{pSym(o)}</Text>
                    <Text style={st.meta}>{o.typeName || o.type || pAction(o)} · {pVolume(o)} lots · #{pTicket(o)}</Text>
                  </View>
                  <Text style={st.pxVal}>{pOpen(o) || num('priceOrder', 'PriceOrder')(o) || '—'}</Text>
                </View>
                <TouchableOpacity style={[st.act, st.actClose, { alignSelf: 'flex-start', marginTop: 12 }]}
                  onPress={() => cancelOrder(login, pTicket(o), refetchOrders)}>
                  <Feather name="trash-2" size={15} color={colors.red} />
                  <Text style={[st.actTxt, { color: colors.red }]}>Cancel Order</Text>
                </TouchableOpacity>
              </View>
            ))}
          </>
        ) : null}
      </ScrollView>

      <ActionSheet
        sheet={sheet}
        login={login}
        onClose={() => setSheet(null)}
        onDone={() => { setSheet(null); refreshAll(); }}
      />
    </SafeAreaView>
  );
}

function Px({ lbl, v }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={{ flex: 1 }}>
      <Text style={st.pxLbl}>{lbl}</Text>
      <Text style={st.pxVal}>{typeof v === 'number' ? v.toFixed(v >= 1000 ? 2 : 5) : v}</Text>
    </View>
  );
}

function alertMsg(title, m) { Platform.OS === 'web' ? window.alert(m) : Alert.alert(title, m); }

async function confirmCloseAll(login, refresh) {
  const go = async () => {
    try { await api.post(`/client/accounts/${login}/close-all`, {}); invalidate(`/client/accounts/${login}/positions`); refresh(); }
    catch (e) { alertMsg('Error', e.message || 'Could not close all'); }
  };
  if (Platform.OS === 'web') { if (window.confirm('Close ALL open positions on this account?')) go(); }
  else Alert.alert('Close All', 'Close ALL open positions on this account?', [{ text: 'Cancel' }, { text: 'Close All', style: 'destructive', onPress: go }]);
}

async function cancelOrder(login, ticket, refetch) {
  const go = async () => {
    try { await api.raw.delete(`/client/accounts/${login}/orders/${ticket}`); invalidate(`/client/accounts/${login}/orders`); refetch(); }
    catch (e) { alertMsg('Error', e.message || 'Could not cancel'); }
  };
  if (Platform.OS === 'web') { if (window.confirm('Cancel this pending order?')) go(); }
  else Alert.alert('Cancel Order', 'Cancel this pending order?', [{ text: 'No' }, { text: 'Yes', style: 'destructive', onPress: go }]);
}

function ActionSheet({ sheet, login, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const pos = sheet?.pos;
  const type = sheet?.type;
  const [vol, setVol] = useState('');
  const [sl, setSl] = useState('');
  const [tp, setTp] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (pos) {
      setVol(String(pVolume(pos)));
      setSl(pSl(pos) ? String(pSl(pos)) : '');
      setTp(pTp(pos) ? String(pTp(pos)) : '');
      setError('');
    }
  }, [pos, type]);

  if (!sheet) return null;
  const ticket = pTicket(pos);
  const symbol = pSym(pos);

  async function closeIt() {
    setBusy(true); setError('');
    try {
      const full = parseFloat(vol) >= pVolume(pos);
      await api.post(`/client/accounts/${login}/positions/${ticket}/close`, full ? {} : { volume: parseFloat(vol) });
      invalidate(`/client/accounts/${login}/positions`);
      onDone();
    } catch (e) { setError(e.message || 'Close failed'); } finally { setBusy(false); }
  }

  async function saveSltp() {
    setBusy(true); setError('');
    try {
      await api.post(`/client/accounts/${login}/positions/${ticket}/sltp`, { symbol, sl: parseFloat(sl) || 0, tp: parseFloat(tp) || 0 });
      invalidate(`/client/accounts/${login}/positions`);
      onDone();
    } catch (e) { setError(e.message || 'Update failed'); } finally { setBusy(false); }
  }

  return (
    <Modal visible transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>{type === 'close' ? 'Close Position' : 'Set SL / TP'} · {symbol}</Text>
        {type === 'close' ? (
          <>
            <Text style={st.note}>Enter a smaller volume to partially close, or leave the full size to close it all.</Text>
            <Field label={`Volume (max ${pVolume(pos)})`} keyboardType="decimal-pad" value={vol} onChangeText={setVol} />
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Close Position" variant="danger" loading={busy} onPress={closeIt} />
          </>
        ) : (
          <>
            <View style={{ flexDirection: 'row', gap: 12 }}>
              <View style={{ flex: 1 }}><Field label="Stop Loss" keyboardType="decimal-pad" value={sl} onChangeText={setSl} placeholder="0.00" /></View>
              <View style={{ flex: 1 }}><Field label="Take Profit" keyboardType="decimal-pad" value={tp} onChangeText={setTp} placeholder="0.00" /></View>
            </View>
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Save SL / TP" loading={busy} onPress={saveSltp} />
          </>
        )}
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  hero: { backgroundColor: colors.navy, borderRadius: radius.lg, padding: space.lg },
  heroLbl: { color: '#9fb0cc', fontSize: 12, fontWeight: '600' },
  heroVal: { fontSize: 32, fontWeight: '900', marginTop: 4, fontVariant: ['tabular-nums'] },
  heroRow: { flexDirection: 'row', gap: 18, marginTop: 8 },
  heroSub: { color: '#cdd6e6', fontSize: 12 },
  tradeBtnRow: { flexDirection: 'row', marginTop: space.md },

  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },

  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  cardTop: { flexDirection: 'row', alignItems: 'center' },
  dir: { width: 46, height: 32, borderRadius: 8, alignItems: 'center', justifyContent: 'center' },
  dirTxt: { fontWeight: '900', fontSize: 12 },
  sym: { color: colors.fg, fontWeight: '800', fontSize: 16 },
  meta: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  profit: { fontSize: 17, fontWeight: '900', fontVariant: ['tabular-nums'] },

  priceRow: { flexDirection: 'row', marginTop: space.md, borderTopWidth: 1, borderTopColor: colors.border, paddingTop: space.md },
  pxLbl: { color: colors.fg3, fontSize: 11 },
  pxVal: { color: colors.fg, fontSize: 13, fontWeight: '700', marginTop: 2, fontVariant: ['tabular-nums'] },

  actRow: { flexDirection: 'row', gap: 10, marginTop: space.md },
  act: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 11, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid },
  actClose: { borderColor: colors.red + '55', backgroundColor: colors.redDim },
  actTxt: { color: colors.fg, fontWeight: '700', fontSize: 13 },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginBottom: space.md },
  note: { color: colors.fg2, fontSize: 13, marginBottom: space.md, lineHeight: 19 },
  err: { color: colors.red, fontSize: 13, marginBottom: 8, fontWeight: '600' },
});
