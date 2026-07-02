import React, { useState, useMemo } from 'react';
import { View, Text, TouchableOpacity, StyleSheet, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { useAuth } from '../../auth/AuthContext';
import { useFetch } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { AppBar, FloatingNav, Sheet, NavyIcon } from '../../components/celestial';
import ClientDashboard from './ClientDashboard';
import AccountsScreen from './AccountsScreen';
import MarketsScreen from './MarketsScreen';
import FundsScreen from './FundsScreen';
import MenuScreen from './MenuScreen';

const TABS = [
  { key: 'dashboard', label: 'Dashboard', icon: 'grid',        title: 'Dashboard' },
  { key: 'accounts',  label: 'Accounts',  icon: 'bar-chart-2', title: 'Trading Accounts' },
  { key: 'trade',     label: 'Trade',     icon: 'activity',    title: 'Markets' },
  { key: 'funds',     label: 'Funds',     icon: 'credit-card', title: 'Funds' },
  { key: 'more',      label: 'More',      icon: 'menu',        title: 'Menu' },
];

export default function ClientShell({ navigation }) {
  const { user, logout } = useAuth();
  const { colors, statusColor } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [tab, setTab] = useState('dashboard');
  const [sheet, setSheet] = useState(null);

  const summary = useFetch('/client/dashboard');
  const ib = useFetch('/client/ib');
  const accts = useFetch('/client/accounts');
  const isIb = !!ib.data?.is_ib;
  const totals = summary.data?.totals || {};
  const initials = (user?.name || user?.email || 'U').trim().slice(0, 2).toUpperCase();
  const active = TABS.find((t) => t.key === tab) || TABS[0];

  const accounts = accts.data || [];
  const [activeLogin, setActiveLogin] = useState(null);
  const activeAccount = useMemo(() => {
    if (!accounts.length) return null;
    return accounts.find((a) => a.login === activeLogin) || accounts.find((a) => a.is_primary) || accounts[0];
  }, [accounts, activeLogin]);

  const onNav = (it) => (it.sheet ? setSheet(it.sheet) : setTab(it.key));
  const switchAccount = (a) => { setActiveLogin(a.login); setSheet(null); };

  const confirmLogout = () => {
    setSheet(null);
    const run = () => logout();
    Platform.OS === 'web' ? (window.confirm('Log out?') && run())
      : Alert.alert('Log out', 'Are you sure?', [{ text: 'Cancel' }, { text: 'Log out', style: 'destructive', onPress: run }]);
  };

  return (
    <SafeAreaView style={st.wrap} edges={['top', 'left', 'right']}>
      <AppBar title={active.title || 'HijaMarket'} balance={activeAccount ? activeAccount.balance : (totals.balance || 0)} initials={initials}
        accountLabel={activeAccount ? `#${activeAccount.login} · ${activeAccount.label}` : null}
        onAccountPress={accounts.length > 1 ? () => setSheet('accounts') : undefined}
        onWallet={() => setTab('funds')} />

      <View style={st.body}>
        {tab === 'dashboard' && <ClientDashboard navigation={navigation} onGoAccounts={() => setTab('accounts')} />}
        {tab === 'accounts' && <AccountsScreen navigation={navigation} />}
        {tab === 'trade' && <MarketsScreen navigation={navigation} />}
        {tab === 'funds' && <FundsScreen navigation={navigation}
          balance={activeAccount ? activeAccount.balance : (totals.balance || 0)}
          accountLabel={activeAccount ? `#${activeAccount.login} · ${activeAccount.label}` : null} />}
        {tab === 'more' && <MenuScreen navigation={navigation} user={user} initials={initials} isIb={isIb} onLogout={confirmLogout} />}
      </View>

      <FloatingNav items={TABS} active={tab} onPress={onNav} />

      {/* Account switcher — quick-switch the active trading account */}
      <Sheet visible={sheet === 'accounts'} title="Switch Account" onClose={() => setSheet(null)}>
        {accounts.map((a, i) => {
          const on = activeAccount?.login === a.login;
          return (
            <TouchableOpacity key={a.id} activeOpacity={0.7} onPress={() => switchAccount(a)}
              style={[st.acctRow, i < accounts.length - 1 && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
              <NavyIcon name="bar-chart-2" tile={40} size={18} bg={on ? undefined : colors.cardAlt} />
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.acctLabel}>{a.label}</Text>
                <Text style={st.acctSub}>#{a.login}{a.is_primary ? ' · Primary' : ''} · {money(a.balance, a.currency)}</Text>
              </View>
              <View style={[st.acctBadge, { backgroundColor: statusColor(a.status) + '1f' }]}>
                <Text style={[st.acctBadgeTxt, { color: statusColor(a.status) }]}>{a.status || 'offline'}</Text>
              </View>
              {on ? <Feather name="check-circle" size={18} color={colors.primary} style={{ marginLeft: 10 }} /> : null}
            </TouchableOpacity>
          );
        })}
        <TouchableOpacity style={st.acctViewAll} activeOpacity={0.8} onPress={() => { setSheet(null); setTab('accounts'); }}>
          <Text style={st.acctViewAllTxt}>Manage All Accounts</Text>
          <Feather name="arrow-right" size={16} color={colors.accent} />
        </TouchableOpacity>
      </Sheet>

    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg },
  body: { flex: 1 },
  acctRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12 },
  acctLabel: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  acctSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  acctBadge: { paddingHorizontal: 10, paddingVertical: 4, borderRadius: radius.pill },
  acctBadgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  acctViewAll: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: space.md, marginTop: space.xs },
  acctViewAllTxt: { color: colors.accent, fontWeight: '700', fontSize: 14 },
});
