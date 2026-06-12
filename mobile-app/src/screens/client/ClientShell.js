import React, { useState } from 'react';
import { View, StyleSheet, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useAuth } from '../../auth/AuthContext';
import { useFetch } from '../../hooks';
import { colors } from '../../theme';
import { AppBar, FloatingNav, Sheet, SheetRow } from '../../components/celestial';
import ClientDashboard from './ClientDashboard';
import AccountsScreen from './AccountsScreen';
import MarketsScreen from './MarketsScreen';

const TABS = [
  { key: 'dashboard', label: 'Dashboard', icon: 'grid',        title: 'Dashboard' },
  { key: 'accounts',  label: 'Accounts',  icon: 'bar-chart-2', title: 'Trading Accounts' },
  { key: 'trade',     label: 'Trade',     icon: 'activity',    title: 'Markets' },
  { key: 'funds',     label: 'Funds',     icon: 'credit-card', sheet: 'funds' },
  { key: 'more',      label: 'More',      icon: 'menu',        sheet: 'more' },
];

export default function ClientShell({ navigation }) {
  const { user, logout } = useAuth();
  const [tab, setTab] = useState('dashboard');
  const [sheet, setSheet] = useState(null);

  const summary = useFetch('/client/dashboard');
  const ib = useFetch('/client/ib');
  const isIb = !!ib.data?.is_ib;
  const totals = summary.data?.totals || {};
  const initials = (user?.name || user?.email || 'U').trim().slice(0, 2).toUpperCase();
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
      <AppBar title={active.title || 'HijaMarket'} balance={totals.balance || 0} initials={initials}
        onWallet={() => setSheet('funds')} />

      <View style={st.body}>
        {tab === 'dashboard' && <ClientDashboard navigation={navigation} onGoAccounts={() => setTab('accounts')} />}
        {tab === 'accounts' && <AccountsScreen navigation={navigation} />}
        {tab === 'trade' && <MarketsScreen navigation={navigation} />}
      </View>

      <FloatingNav items={TABS} active={tab} onPress={onNav} />

      {/* Funds sheet — exact module set */}
      <Sheet visible={sheet === 'funds'} title="Funds" onClose={() => setSheet(null)}>
        <SheetRow icon="arrow-down-circle" label="Deposit (Card / Crypto / Bank)" onPress={() => go('Funding')} />
        <SheetRow icon="arrow-up-circle" label="Withdrawal" onPress={() => go('Withdraw')} />
        <SheetRow icon="repeat" label="Internal Transfer" onPress={() => go('Transfer')} />
        <SheetRow icon="refresh-cw" label="Currency Exchange" onPress={() => go('Exchange')} />
        <SheetRow icon="credit-card" label="Saved Payment Methods" onPress={() => go('SavedMethods')} />
        <SheetRow icon="shuffle" label="Transfer History" onPress={() => go('TransferHistory')} />
        <SheetRow icon="list" label="Transaction History" onPress={() => go('Activity')} last />
      </Sheet>

      {/* More sheet — IB folded in (shown when the client is an IB) */}
      <Sheet visible={sheet === 'more'} title="Menu" onClose={() => setSheet(null)}>
        {isIb ? <SheetRow icon="briefcase" label="IB Dashboard" chevron onPress={() => go('IbArea')} /> : null}
        <SheetRow icon="bell" label="Price Alerts" chevron onPress={() => go('Alerts')} />
        <SheetRow icon="percent" label="Trading Calculators" chevron onPress={() => go('Calculators')} />
        <SheetRow icon="rss" label="Market News" chevron onPress={() => go('News')} />
        <SheetRow icon="calendar" label="Economic Calendar" chevron onPress={() => go('Calendar')} />
        <SheetRow icon="zap" label="Signals & Bias" chevron onPress={() => go('Signals')} />
        <SheetRow icon="copy" label="Copy Trading" chevron onPress={() => go('CopyTrading')} />
        <SheetRow icon="users" label="Become a Provider" chevron onPress={() => go('BecomeProvider')} />
        <SheetRow icon="gift" label="Rewards & Loyalty" chevron onPress={() => go('Rewards')} />
        <SheetRow icon="award" label="Contests" chevron onPress={() => go('Contests')} />
        <SheetRow icon="book-open" label="Academy" chevron onPress={() => go('Academy')} />
        <SheetRow icon="award" label="Promotions" chevron onPress={() => go('Promotions')} />
        <SheetRow icon="message-circle" label="Live Support" chevron onPress={() => go('LiveChat')} />
        <SheetRow icon="user" label="Personal Details" chevron onPress={() => go('EditProfile')} />
        <SheetRow icon="bar-chart-2" label="PAMM" chevron onPress={() => go('Pamm')} />
        <SheetRow icon="shield" label="Verify Identity (KYC)" chevron onPress={() => go('KycUpload')} />
        <SheetRow icon="file-text" label="My Documents" chevron onPress={() => go('Documents')} />
        <SheetRow icon="gift" label="Refer a Friend" chevron onPress={() => go('Referral')} />
        <SheetRow icon="lock" label="Security" chevron onPress={() => go('Security')} />
        <SheetRow icon="message-square" label="Support Tickets" chevron onPress={() => go('Tickets')} />
        <SheetRow icon="bell" label="Notifications" chevron onPress={() => go('Notifications')} />
        <SheetRow icon="volume-2" label="Announcements" chevron onPress={() => go('Announcements')} />
        <SheetRow icon="help-circle" label="Help Center" chevron onPress={() => go('Help')} />
        <SheetRow icon="settings" label="Settings" chevron onPress={() => go('Profile')} />
        <SheetRow icon="log-out" label="Logout" danger onPress={confirmLogout} last />
      </Sheet>
    </SafeAreaView>
  );
}

const st = StyleSheet.create({ wrap: { flex: 1, backgroundColor: colors.bg }, body: { flex: 1 } });
