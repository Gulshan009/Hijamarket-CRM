import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet, TouchableOpacity, Share, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Screen, Card, Title, Subtle, Field, Button, Loader, Empty, Badge } from '../../../components/ui';
import { useFetch, invalidate } from '../../../hooks';
import { api } from '../../../api';
import { radius, space, money, statusColor } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');

/* ── Commissions ledger ─────────────────────────────────────────────────────── */
export function IbCommissionsScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/commissions');
  if (loading) return <Loader />;
  const rows = data || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Commissions</Title>
      {rows.length === 0 ? <Empty icon="💰" text="No commissions yet" /> : (
        <Card style={{ paddingVertical: 0 }}>
          {rows.map((c, i) => (
            <View key={c.id} style={[s.row, i < rows.length - 1 && s.div]}>
              <View style={{ flex: 1 }}>
                <Text style={s.name}>{c.client_name?.trim() || `Client #${c.client_id || ''}`}</Text>
                <Subtle>{(c.symbol || c.commission_type)} · {c.lots ? c.lots + ' lots' : ''} · L{c.level}</Subtle>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={[s.amt, { color: colors.green }]}>{money(c.amount)}</Text>
                <Badge label={c.status} />
              </View>
            </View>
          ))}
        </Card>
      )}
    </Screen>
  );
}

/* ── Commission calculator ──────────────────────────────────────────────────── */
export function IbCalculatorScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading } = useFetch('/client/ib/rates');
  const [lots, setLots] = useState('1');
  if (loading) return <Loader />;
  const rate = Number(data?.global_lot_rate || 0) || (data?.tiers?.[0]?.rate_per_lot ? Number(data.tiers[0].rate_per_lot) : 0);
  const est = (parseFloat(lots) || 0) * rate;
  return (
    <Screen>
      <Title style={{ marginBottom: space.lg }}>Commission Calculator</Title>
      <Card>
        <Field label="Volume (lots)" keyboardType="decimal-pad" value={lots} onChangeText={setLots} />
        <View style={s.calcRow}><Subtle>Rate per lot</Subtle><Text style={s.calcVal}>{money(rate)}</Text></View>
        <View style={[s.calcRow, { borderTopWidth: 1, borderTopColor: colors.border, paddingTop: 12, marginTop: 4 }]}>
          <Text style={{ color: colors.fg, fontWeight: '800', fontSize: 16 }}>Estimated commission</Text>
          <Text style={{ color: colors.green, fontWeight: '900', fontSize: 20 }}>{money(est)}</Text>
        </View>
      </Card>
      {data?.tiers?.length ? (
        <>
          <Text style={s.section}>Tier rates</Text>
          <Card style={{ paddingVertical: 0 }}>
            {data.tiers.map((t, i) => (
              <View key={i} style={[s.row, i < data.tiers.length - 1 && s.div]}>
                <Text style={s.name}>L{t.level} · {t.asset_class}</Text>
                <Text style={s.amt}>{money(t.rate_per_lot)}/lot</Text>
              </View>
            ))}
          </Card>
        </>
      ) : null}
      <Subtle style={{ marginTop: space.md, textAlign: 'center' }}>Estimates only — final commission depends on instrument & group.</Subtle>
    </Screen>
  );
}

/* ── Client activity ────────────────────────────────────────────────────────── */
export function IbActivityScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/activity');
  if (loading) return <Loader />;
  const rows = data || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Client Activity</Title>
      {rows.length === 0 ? <Empty icon="📈" text="No referred-client activity yet" /> : rows.map((c) => (
        <Card key={c.id} style={{ marginBottom: space.sm }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
            <Text style={s.name}>{c.name?.trim() || c.email}</Text>
            <Badge label={c.status} />
          </View>
          <View style={{ flexDirection: 'row', marginTop: 8 }}>
            <Mini label="Deposits" value={money(c.total_deposits_amount)} />
            <Mini label="Last trade" value={fmtDate(c.last_trade_at)} />
            <Mini label="Last login" value={fmtDate(c.last_login_at)} />
          </View>
        </Card>
      ))}
    </Screen>
  );
}

/* ── Referral links manager ─────────────────────────────────────────────────── */
export function IbLinksScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/links');
  const [label, setLabel] = useState('');
  const [busy, setBusy] = useState(false);
  if (loading) return <Loader />;
  const links = data?.links || [];

  async function create() {
    if (!label.trim()) return;
    setBusy(true);
    try { await api.post('/client/ib/links', { label }); setLabel(''); invalidate('/client/ib/links'); refetch(); }
    catch (e) { Platform.OS === 'web' ? window.alert(e.message) : Alert.alert('Error', e.message); }
    finally { setBusy(false); }
  }
  async function toggle(id) { try { await api.post(`/client/ib/links/${id}/toggle`, {}); invalidate('/client/ib/links'); refetch(); } catch {} }
  async function share(url) {
    if (Platform.OS === 'web') { try { await navigator.clipboard.writeText(url); window.alert('Copied'); } catch {} }
    else Share.share({ message: url });
  }

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.md }}>Referral Links</Title>
      <Card style={{ marginBottom: space.lg, backgroundColor: colors.accentDim, borderColor: colors.accent + '44' }}>
        <Subtle>Default link</Subtle>
        <Text style={{ color: colors.accent, fontWeight: '800', marginTop: 4 }}>{data?.default_code}</Text>
        <TouchableOpacity onPress={() => share(data?.default_url)} style={s.shareSm}><Feather name="share-2" size={14} color="#04140F" /><Text style={s.shareTxt}>Share</Text></TouchableOpacity>
      </Card>

      <View style={{ flexDirection: 'row', gap: 8, marginBottom: space.lg }}>
        <View style={{ flex: 1 }}><Field placeholder="New link label (e.g. Instagram)" value={label} onChangeText={setLabel} /></View>
        <Button title="Add" loading={busy} onPress={create} style={{ height: 48, paddingHorizontal: 18 }} />
      </View>

      {links.map((l) => (
        <Card key={l.id} style={{ marginBottom: space.sm }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
            <View style={{ flex: 1 }}>
              <Text style={s.name}>{l.label}</Text>
              <Subtle numberOfLines={1}>{l.url}</Subtle>
            </View>
            <TouchableOpacity onPress={() => toggle(l.id)}>
              <Badge label={l.is_active ? 'active' : 'paused'} tone={l.is_active ? colors.green : colors.fg3} />
            </TouchableOpacity>
          </View>
          <View style={{ flexDirection: 'row', marginTop: 10, alignItems: 'center' }}>
            <Mini label="Clicks" value={String(l.clicks || 0)} />
            <Mini label="Signups" value={String(l.registrations || 0)} />
            <TouchableOpacity onPress={() => share(l.url)} style={s.shareSm}><Feather name="share-2" size={14} color="#04140F" /><Text style={s.shareTxt}>Share</Text></TouchableOpacity>
          </View>
        </Card>
      ))}
    </Screen>
  );
}

/* ── Marketing materials ────────────────────────────────────────────────────── */
export function IbMaterialsScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/materials');
  if (loading) return <Loader />;
  const rows = data || [];
  const open = (url) => { if (url) Platform.OS === 'web' ? window.open(url) : Share.share({ message: url }); };
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Marketing Materials</Title>
      {rows.length === 0 ? <Empty icon="🎨" text="No marketing materials available yet" /> : rows.map((m) => (
        <TouchableOpacity key={m.id} activeOpacity={0.85} onPress={() => open(m.file_url)}>
          <Card style={{ marginBottom: space.sm, flexDirection: 'row', alignItems: 'center' }}>
            <View style={s.matIcon}><Feather name={m.type === 'video' ? 'video' : m.type === 'banner' ? 'image' : 'file'} size={20} color={colors.accent} /></View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={s.name}>{m.title}</Text>
              <Subtle numberOfLines={1}>{m.description || m.type}</Subtle>
            </View>
            <Feather name="download" size={18} color={colors.fg3} />
          </Card>
        </TouchableOpacity>
      ))}
    </Screen>
  );
}

/* ── Reports ────────────────────────────────────────────────────────────────── */
export function IbReportsScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/reports');
  if (loading) return <Loader />;
  const months = data?.by_month || [];
  const types = data?.by_type || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.md }}>Reports</Title>
      <Text style={s.section}>Commission by month</Text>
      {months.length === 0 ? <Empty icon="📊" text="No commission history yet" /> : (
        <Card style={{ paddingVertical: 0 }}>
          {months.map((m, i) => (
            <View key={m.month} style={[s.row, i < months.length - 1 && s.div]}>
              <View style={{ flex: 1 }}><Text style={s.name}>{m.month}</Text><Subtle>{m.deals} deals · {Number(m.lots).toFixed(2)} lots</Subtle></View>
              <Text style={[s.amt, { color: colors.green }]}>{money(m.amount)}</Text>
            </View>
          ))}
        </Card>
      )}
      {types.length ? (
        <>
          <Text style={s.section}>By type</Text>
          <Card style={{ paddingVertical: 0 }}>
            {types.map((t, i) => (
              <View key={i} style={[s.row, i < types.length - 1 && s.div]}>
                <Text style={s.name}>{t.type}</Text>
                <Text style={s.amt}>{money(t.amount)} · {t.deals}</Text>
              </View>
            ))}
          </Card>
        </>
      ) : null}
    </Screen>
  );
}

/* ── Withdrawal history ─────────────────────────────────────────────────────── */
export function IbWithdrawalsScreen() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/ib/withdrawals');
  if (loading) return <Loader />;
  const rows = data || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Withdrawal History</Title>
      {rows.length === 0 ? <Empty icon="🏦" text="No withdrawals yet" /> : rows.map((w) => (
        <Card key={w.id} style={{ marginBottom: space.sm, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
          <View>
            <Text style={s.name}>{money(w.amount)}</Text>
            <Subtle>{w.method}{w.bank_name ? ' · ' + w.bank_name : ''} · {fmtDate(w.created_at)}</Subtle>
          </View>
          <Badge label={w.status} />
        </Card>
      ))}
    </Screen>
  );
}

function Mini({ label, value }) {
  const { colors } = useTheme();
  return (<View style={{ flex: 1 }}><Text style={{ color: colors.fg3, fontSize: 11 }}>{label}</Text><Text style={{ color: colors.fg, fontWeight: '700', fontSize: 13, marginTop: 2 }}>{value}</Text></View>);
}

const makeStyles = (colors) => StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12 },
  div: { borderBottomWidth: 1, borderBottomColor: colors.border },
  name: { color: colors.fg, fontWeight: '700', fontSize: 14 },
  amt: { color: colors.fg, fontWeight: '800', fontSize: 14 },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.lg, marginBottom: space.sm },
  calcRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingVertical: 6 },
  calcVal: { color: colors.fg, fontWeight: '700' },
  shareSm: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: colors.accent, borderRadius: radius.pill, paddingHorizontal: 14, paddingVertical: 7, alignSelf: 'flex-start' },
  shareTxt: { color: '#04140F', fontWeight: '700', fontSize: 12 },
  matIcon: { width: 44, height: 44, borderRadius: 12, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
});
