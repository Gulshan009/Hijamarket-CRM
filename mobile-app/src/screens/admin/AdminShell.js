import React, { useState, useMemo } from 'react';
import { View, StyleSheet, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useAuth } from '../../auth/AuthContext';
import { useFetch } from '../../hooks';
import { useTheme } from '../../ThemeContext';
import { AppBar, FloatingNav, Sheet, SheetRow, ThemeToggleRow } from '../../components/celestial';
import AdminDashboard from './AdminDashboard';
import AdminApprovalsScreen from './AdminApprovalsScreen';
import AdminClientsScreen from './AdminClientsScreen';
import AdminIbsScreen from './AdminIbsScreen';

const TABS = [
  { key: 'overview',  label: 'Overview',  icon: 'grid',        title: 'Admin Console' },
  { key: 'approvals', label: 'Approvals', icon: 'check-circle', title: 'Approvals' },
  { key: 'clients',   label: 'Clients',   icon: 'users',       title: 'Clients' },
  { key: 'more',      label: 'More',      icon: 'menu',        sheet: 'more' },
];

export default function AdminShell({ navigation }) {
  const { user, logout } = useAuth();
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [tab, setTab] = useState('overview');
  const [sheet, setSheet] = useState(null);
  const initials = (user?.name || user?.username || 'AD').trim().slice(0, 2).toUpperCase();
  const active = TABS.find((t) => t.key === tab) || TABS[0];

  const onNav = (it) => (it.sheet ? setSheet(it.sheet) : setTab(it.key));
  const confirmLogout = () => {
    setSheet(null);
    const run = () => logout();
    Platform.OS === 'web' ? (window.confirm('Log out?') && run())
      : Alert.alert('Log out', 'Are you sure?', [{ text: 'Cancel' }, { text: 'Log out', style: 'destructive', onPress: run }]);
  };

  return (
    <SafeAreaView style={st.wrap} edges={['top', 'left', 'right']}>
      <AppBar title={active.title || 'Admin'} balance={0} initials={initials} accent={colors.purple} />
      <View style={st.body}>
        {tab === 'overview' && <AdminDashboard onGoApprovals={() => setTab('approvals')} />}
        {tab === 'approvals' && <AdminApprovalsScreen />}
        {tab === 'clients' && <AdminClientsScreen />}
        {tab === 'ibs' && <AdminIbsScreen />}
      </View>
      <FloatingNav items={TABS} active={tab} onPress={onNav} accent={colors.purple} />

      <Sheet visible={sheet === 'more'} title="Menu" onClose={() => setSheet(null)}>
        <SheetRow icon="briefcase" label="IBs / Partners" chevron onPress={() => { setSheet(null); setTab('ibs'); }} />
        <SheetRow icon="user" label="Profile & Security" chevron onPress={() => { setSheet(null); navigation.navigate('Profile'); }} />
        <ThemeToggleRow />
        <SheetRow icon="log-out" label="Logout" danger onPress={confirmLogout} last />
      </Sheet>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({ wrap: { flex: 1, backgroundColor: colors.bg }, body: { flex: 1 } });
