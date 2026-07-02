import React, { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import {
  View, Text, ScrollView, TouchableOpacity, StyleSheet, Modal, ActivityIndicator,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button } from '../../components/ui';
import { api, uuid } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

const KINDS = [
  { key: 'market', label: 'Market' },
  { key: 'limit', label: 'Limit' },
  { key: 'stop', label: 'Stop' },
];

const fmt = (n, d = 5) => (n == null || isNaN(n) ? '—' : Number(n).toFixed(d));
const tickVal = (t, ...keys) => {
  for (const k of keys) if (t && t[k] != null) return Number(t[k]);
  return null;
};

/**
 * In-app order ticket. Live bid/ask polled from the MT5 bridge; places market
 * or pending (limit/stop) orders, optional SL/TP. Account is taken from
 * route.params.login, else the first live account is chosen.
 */
export default function TradeTerminalScreen({ route, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: accounts } = useFetch('/client/accounts');
  const paramLogin = route.params?.login;
  const [login, setLogin] = useState(paramLogin || null);

  // Default to the passed account, else the first active (live) one.
  useEffect(() => {
    if (!login && accounts?.length) {
      const live = accounts.find((a) => a.status === 'active') || accounts[0];
      setLogin(live?.login);
    }
  }, [accounts, login]);

  const acct = (accounts || []).find((a) => a.login === login);

  const [symbol, setSymbol] = useState((route.params?.symbol || 'EURUSD').toUpperCase());
  const [side, setSide] = useState('buy');
  const [kind, setKind] = useState('market');
  const [volume, setVolume] = useState('0.01');
  const [price, setPrice] = useState('');
  const [sl, setSl] = useState('');
  const [tp, setTp] = useState('');
  const [tick, setTick] = useState(null);
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [pickSym, setPickSym] = useState(false);

  // Poll the live quote every 2s while the screen is open.
  const poll = useCallback(async () => {
    try { setTick(await api.get(`/client/symbols/${encodeURIComponent(symbol)}/tick`)); }
    catch { /* keep last tick */ }
  }, [symbol]);

  useEffect(() => {
    setTick(null);
    poll();
    const id = setInterval(poll, 2000);
    return () => clearInterval(id);
  }, [poll]);

  const bid = tickVal(tick, 'bid', 'Bid');
  const ask = tickVal(tick, 'ask', 'Ask');
  const refPrice = side === 'buy' ? ask : bid;

  const stepVol = (delta) => {
    const v = Math.max(0.01, Math.round((parseFloat(volume || '0') + delta) * 100) / 100);
    setVolume(v.toFixed(2));
  };

  const validate = () => {
    const v = parseFloat(volume);
    if (!login) return 'Select a trading account';
    if (!symbol) return 'Choose a symbol';
    if (!v || v < 0.01 || v > 500) return 'Volume must be between 0.01 and 500 lots';
    if (kind !== 'market' && !(parseFloat(price) > 0)) return 'Enter a trigger price for a pending order';
    return '';
  };

  const open = () => {
    const e = validate();
    if (e) { setError(e); return; }
    setError(''); setConfirm(true);
  };

  async function submit() {
    setBusy(true); setError('');
    try {
      const body = {
        symbol, side, kind,
        volume: parseFloat(volume),
        price: kind === 'market' ? 0 : parseFloat(price),
        sl: parseFloat(sl) || 0,
        tp: parseFloat(tp) || 0,
      };
      const res = await api.post(`/client/accounts/${login}/orders`, body, { idempotencyKey: uuid() });
      invalidate(`/client/accounts/${login}/positions`);
      invalidate(`/client/accounts/${login}/orders`);
      setConfirm(false);
      setResult(res?.data || { symbol, side, kind, volume: body.volume });
    } catch (e) {
      setError(e.message || 'Order failed');
      setConfirm(false);
    } finally { setBusy(false); }
  }

  const reset = () => { setResult(null); setSl(''); setTp(''); setPrice(''); };

  if (result) {
    return (
      <SafeAreaView style={st.screen} edges={['left', 'right']}>
        <View style={st.done}>
          <View style={st.doneIcon}><Feather name="check" size={34} color="#fff" /></View>
          <Text style={st.doneTitle}>{result.kind === 'market' ? 'Order Executed' : 'Pending Order Placed'}</Text>
          <Text style={st.doneSub}>
            {result.side?.toUpperCase()} {result.volume} {result.symbol}
            {result.dealId ? `  ·  #${result.dealId}` : ''}
          </Text>
          {result.kind === 'market' && (parseFloat(sl) || parseFloat(tp)) && !result.slTpApplied ? (
            <Text style={st.warn}>Order filled, but SL/TP couldn't be attached automatically — set it from Open Positions.</Text>
          ) : null}
          <Button title="View Positions" onPress={() => navigation.replace('Positions', { login })} style={{ marginTop: 24, alignSelf: 'stretch' }} />
          <Button title="Place Another" variant="ghost" onPress={reset} style={{ marginTop: 10, alignSelf: 'stretch' }} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        {/* Account selector */}
        <Text style={st.cap}>Account</Text>
        <View style={st.acctRow}>
          {(accounts || []).slice(0, 4).map((a) => {
            const on = a.login === login;
            return (
              <TouchableOpacity key={a.login} onPress={() => setLogin(a.login)} activeOpacity={0.85}
                style={[st.acctChip, on ? st.acctOn : st.acctOff]}>
                <Text style={[st.acctChipTxt, { color: on ? '#04140F' : colors.fg }]}>#{a.login}</Text>
              </TouchableOpacity>
            );
          })}
        </View>
        {acct ? <Text style={st.acctBal}>Balance {money(acct.balance, acct.currency)} · Free {money(acct.marginFree, acct.currency)}</Text> : null}

        {/* Symbol + live quote */}
        <TouchableOpacity activeOpacity={0.85} onPress={() => setPickSym(true)} style={st.symBar}>
          <View>
            <Text style={st.symName}>{symbol}</Text>
            <Text style={st.symHint}>Tap to change symbol</Text>
          </View>
          <View style={st.quote}>
            <View style={st.quoteCol}>
              <Text style={st.quoteLbl}>BID</Text>
              <Text style={[st.quoteVal, { color: colors.red }]}>{fmt(bid)}</Text>
            </View>
            <View style={st.quoteCol}>
              <Text style={st.quoteLbl}>ASK</Text>
              <Text style={[st.quoteVal, { color: colors.green }]}>{fmt(ask)}</Text>
            </View>
          </View>
        </TouchableOpacity>

        {/* Buy / Sell */}
        <View style={st.sideRow}>
          <TouchableOpacity activeOpacity={0.85} onPress={() => setSide('sell')}
            style={[st.sideBtn, { backgroundColor: side === 'sell' ? colors.red : colors.redDim }]}>
            <Text style={[st.sideTxt, { color: side === 'sell' ? '#fff' : colors.red }]}>SELL</Text>
            <Text style={[st.sidePx, { color: side === 'sell' ? '#fff' : colors.red }]}>{fmt(bid)}</Text>
          </TouchableOpacity>
          <TouchableOpacity activeOpacity={0.85} onPress={() => setSide('buy')}
            style={[st.sideBtn, { backgroundColor: side === 'buy' ? colors.green : colors.greenDim }]}>
            <Text style={[st.sideTxt, { color: side === 'buy' ? '#fff' : colors.green }]}>BUY</Text>
            <Text style={[st.sidePx, { color: side === 'buy' ? '#fff' : colors.green }]}>{fmt(ask)}</Text>
          </TouchableOpacity>
        </View>

        {/* Order type */}
        <View style={st.kindRow}>
          {KINDS.map((k) => {
            const on = k.key === kind;
            return (
              <TouchableOpacity key={k.key} onPress={() => setKind(k.key)} activeOpacity={0.85}
                style={[st.kindBtn, on ? st.kindOn : st.kindOff]}>
                <Text style={[st.kindTxt, { color: on ? colors.fg : colors.fg2 }]}>{k.label}</Text>
              </TouchableOpacity>
            );
          })}
        </View>

        {/* Volume stepper */}
        <Text style={st.cap}>Volume (lots)</Text>
        <View style={st.stepRow}>
          <TouchableOpacity style={st.step} onPress={() => stepVol(-0.01)}><Feather name="minus" size={20} color={colors.fg} /></TouchableOpacity>
          <View style={st.volBox}><Text style={st.volTxt}>{volume}</Text></View>
          <TouchableOpacity style={st.step} onPress={() => stepVol(0.01)}><Feather name="plus" size={20} color={colors.fg} /></TouchableOpacity>
          {[0.1, 1].map((d) => (
            <TouchableOpacity key={d} style={st.stepLg} onPress={() => stepVol(d)}>
              <Text style={st.stepLgTxt}>+{d}</Text>
            </TouchableOpacity>
          ))}
        </View>

        {kind !== 'market' ? (
          <Field label="Trigger price" keyboardType="decimal-pad" value={price} onChangeText={setPrice} placeholder={fmt(refPrice)} />
        ) : null}

        <View style={{ flexDirection: 'row', gap: 12 }}>
          <View style={{ flex: 1 }}><Field label="Stop Loss (optional)" keyboardType="decimal-pad" value={sl} onChangeText={setSl} placeholder="0.00" /></View>
          <View style={{ flex: 1 }}><Field label="Take Profit (optional)" keyboardType="decimal-pad" value={tp} onChangeText={setTp} placeholder="0.00" /></View>
        </View>

        {error ? <Text style={st.err}>{error}</Text> : null}

        <Button
          title={`${side === 'buy' ? 'Buy' : 'Sell'} ${volume} ${symbol}`}
          onPress={open}
          style={{ backgroundColor: side === 'buy' ? colors.green : colors.red, marginTop: space.sm }}
        />
        <TouchableOpacity onPress={() => navigation.navigate('Positions', { login })} style={st.posLink} activeOpacity={0.7}>
          <Feather name="layers" size={16} color={colors.accent} />
          <Text style={st.posLinkTxt}>Open Positions & Orders</Text>
        </TouchableOpacity>
      </ScrollView>

      {/* Confirm */}
      <Modal visible={confirm} transparent animationType="slide" onRequestClose={() => setConfirm(false)}>
        <View style={st.backdrop} />
        <View style={st.sheet}>
          <Text style={st.sheetTitle}>Confirm Order</Text>
          <Conf k="Account" v={`#${login}`} />
          <Conf k="Symbol" v={symbol} />
          <Conf k="Side" v={side.toUpperCase()} tone={side === 'buy' ? colors.green : colors.red} />
          <Conf k="Type" v={KINDS.find((x) => x.key === kind)?.label} />
          <Conf k="Volume" v={`${volume} lots`} />
          {kind !== 'market' ? <Conf k="Trigger" v={price} /> : <Conf k="Ref price" v={fmt(refPrice)} />}
          {parseFloat(sl) ? <Conf k="Stop Loss" v={sl} /> : null}
          {parseFloat(tp) ? <Conf k="Take Profit" v={tp} /> : null}
          <Button title="Confirm & Place Order" loading={busy} onPress={submit}
            style={{ backgroundColor: side === 'buy' ? colors.green : colors.red, marginTop: space.md }} />
          <Button title="Cancel" variant="ghost" onPress={() => setConfirm(false)} />
        </View>
      </Modal>

      <SymbolPicker visible={pickSym} current={symbol} onClose={() => setPickSym(false)}
        onPick={(s) => { setSymbol(s); setPickSym(false); }} />
    </SafeAreaView>
  );
}

function Conf({ k, v, tone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={st.conf}>
      <Text style={st.confK}>{k}</Text>
      <Text style={[st.confV, tone && { color: tone }]}>{v}</Text>
    </View>
  );
}

const FALLBACK_SYMBOLS = ['EURUSD', 'GBPUSD', 'USDJPY', 'AUDUSD', 'USDCAD', 'USDCHF', 'NZDUSD', 'EURJPY', 'GBPJPY', 'XAUUSD', 'XAGUSD', 'BTCUSD', 'ETHUSD', 'USOIL'];

function SymbolPicker({ visible, current, onClose, onPick }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading } = useFetch('/client/symbols');
  const [q, setQ] = useState('');
  const raw = (data?.symbols || []).map((s) => (typeof s === 'string' ? s : s.symbol || s.name)).filter(Boolean);
  const list = (raw.length ? raw : FALLBACK_SYMBOLS).filter((s) => s.toUpperCase().includes(q.toUpperCase())).slice(0, 80);
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={[st.sheet, { maxHeight: '80%' }]}>
        <Text style={st.sheetTitle}>Choose Symbol</Text>
        <Field placeholder="Search…" value={q} onChangeText={setQ} autoCapitalize="characters" />
        {loading && !raw.length ? <ActivityIndicator color={colors.primary} style={{ marginVertical: 20 }} /> : null}
        <ScrollView style={{ maxHeight: 360 }} keyboardShouldPersistTaps="handled">
          {list.map((s) => (
            <TouchableOpacity key={s} onPress={() => onPick(s.toUpperCase())} style={st.symRow} activeOpacity={0.7}>
              <Text style={[st.symRowTxt, s === current && { color: colors.accent, fontWeight: '800' }]}>{s}</Text>
              {s === current ? <Feather name="check" size={18} color={colors.accent} /> : null}
            </TouchableOpacity>
          ))}
        </ScrollView>
        <Button title="Close" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  cap: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginBottom: 8, marginTop: space.md },
  acctRow: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
  acctChip: { paddingHorizontal: 14, paddingVertical: 9, borderRadius: radius.pill, borderWidth: 1 },
  acctOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  acctOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  acctChipTxt: { fontWeight: '700', fontSize: 13 },
  acctBal: { color: colors.fg2, fontSize: 12, marginTop: 8 },

  symBar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginTop: space.md },
  symName: { color: colors.fg, fontSize: 20, fontWeight: '900', letterSpacing: 0.5 },
  symHint: { color: colors.fg3, fontSize: 11, marginTop: 2 },
  quote: { flexDirection: 'row', gap: 18 },
  quoteCol: { alignItems: 'flex-end' },
  quoteLbl: { color: colors.fg3, fontSize: 10, fontWeight: '700' },
  quoteVal: { fontSize: 16, fontWeight: '800', marginTop: 2, fontVariant: ['tabular-nums'] },

  sideRow: { flexDirection: 'row', gap: 12, marginTop: space.md },
  sideBtn: { flex: 1, borderRadius: radius.md, alignItems: 'center', paddingVertical: 14 },
  sideTxt: { fontSize: 16, fontWeight: '900', letterSpacing: 1 },
  sidePx: { fontSize: 13, fontWeight: '700', marginTop: 2, fontVariant: ['tabular-nums'] },

  kindRow: { flexDirection: 'row', backgroundColor: colors.cardAlt, borderRadius: radius.md, padding: 4, marginTop: space.md },
  kindBtn: { flex: 1, alignItems: 'center', paddingVertical: 10, borderRadius: radius.sm },
  kindOn: { backgroundColor: colors.cardSolid, shadowColor: '#1f2a44', shadowOpacity: 0.08, shadowRadius: 4, shadowOffset: { width: 0, height: 1 }, elevation: 1 },
  kindOff: {},
  kindTxt: { fontWeight: '700', fontSize: 14 },

  stepRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  step: { width: 48, height: 48, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid, alignItems: 'center', justifyContent: 'center' },
  volBox: { flex: 1, height: 48, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderIn, backgroundColor: colors.cardSolid, alignItems: 'center', justifyContent: 'center' },
  volTxt: { color: colors.fg, fontSize: 18, fontWeight: '800', fontVariant: ['tabular-nums'] },
  stepLg: { paddingHorizontal: 12, height: 48, borderRadius: radius.md, backgroundColor: colors.cardAlt, alignItems: 'center', justifyContent: 'center' },
  stepLgTxt: { color: colors.fg, fontWeight: '800', fontSize: 13 },

  err: { color: colors.red, fontSize: 13, marginTop: 10, fontWeight: '600' },
  posLink: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: space.lg },
  posLinkTxt: { color: colors.accent, fontWeight: '700', fontSize: 14 },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 19, fontWeight: '800', marginBottom: space.md },
  conf: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 9, borderBottomWidth: 1, borderBottomColor: colors.border },
  confK: { color: colors.fg2, fontSize: 14 },
  confV: { color: colors.fg, fontSize: 14, fontWeight: '700' },

  symRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border },
  symRowTxt: { color: colors.fg, fontSize: 15, fontWeight: '600' },

  done: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space.xl },
  doneIcon: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.green, alignItems: 'center', justifyContent: 'center' },
  doneTitle: { color: colors.fg, fontSize: 22, fontWeight: '900', marginTop: 18 },
  doneSub: { color: colors.fg2, fontSize: 15, marginTop: 6, fontWeight: '600' },
  warn: { color: colors.orange, fontSize: 13, textAlign: 'center', marginTop: 14, lineHeight: 19 },
});
