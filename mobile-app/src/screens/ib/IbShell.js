import React, { useState, useMemo } from 'react';
import { View, StyleSheet, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useAuth } from '../../auth/AuthContext';
import { useFetch } from '../../hooks';
import { useTheme } from '../../ThemeContext';
import { AppBar, FloatingNav, Sheet, SheetRow, ThemeToggleRow } from '../../components/celestial';
import IbDashboard from './IbDashboard';
import IbClientsScreen from './IbClientsScreen';
import IbEarningsScreen from './IbEarningsScreen';

const TABS = [
  { key: 'dashboard', label: 'Dashboard', icon: 'grid',     title: 'Partner Dashboard' },
  { key: 'clients',   label: 'Network',   icon: 'users',    title: 'My Network' },
  { key: 'earnings',  label: 'Earnings',  icon: 'dollar-sign', title: 'Earnings' },
  { key: 'more',      label: 'More',      icon: 'menu',     sheet: 'more' },
];

export default function IbShell({ navigation }) {
  const { user, logout } = useAuth();
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [tab, setTab] = useState('dashboard');
  const [sheet, setSheet] = useState(null);
  const summary = useFetch('/ib/dashboard');
  const comm = summary.data?.totals?.comm_balance || 0;
  const initials = (user?.name || user?.email || 'IB').trim().slice(0, 2).toUpperCase();
  const active = TABS.find((t) => t.key === tab) || TABS[0];

  const onNav = (it) => (it.sheet ? setSheet(it.sheet) : setTab(it.key));
  const go = (route) => { setSheet(null); navigation.navigate(route); };
  const confirmLogout = () => {
    setSheet(null);
    const run = () => logout();
    Platform.OS === 'web' ? (window.confirm('Log out?') && run())
      : Alert.alert('Log out', 'Are you sure?', [{ text: 'Cancel' }, { text: 'Log out', style: 'destructive', onPress: run }]);
  };

  return (
    <SafeAreaView style={st.wrap} edges={['top', 'left', 'right']}>
      <AppBar title={active.title || 'Partner'} balance={comm} initials={initials} accent={colors.green}
        onWallet={() => setTab('earnings')} />
      <View style={st.body}>
        {tab === 'dashboard' && <IbDashboard navigation={navigation} onWithdraw={() => setTab('earnings')} />}
        {tab === 'clients' && <IbClientsScreen />}
        {tab === 'earnings' && <IbEarningsScreen />}
      </View>
      <FloatingNav items={TABS} active={tab} onPress={onNav} accent={colors.green} />

      <Sheet visible={sheet === 'more'} title="Menu" onClose={() => setSheet(null)}>
        <SheetRow icon="user" label="Profile & Security" chevron onPress={() => go('Profile')} />
        <ThemeToggleRow />
        <SheetRow icon="log-out" label="Logout" danger onPress={confirmLogout} last />
      </Sheet>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({ wrap: { flex: 1, backgroundColor: colors.bg }, body: { flex: 1 } });
