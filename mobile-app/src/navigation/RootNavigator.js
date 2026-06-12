import React from 'react';
import { NavigationContainer, DefaultTheme } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';

import { useAuth } from '../auth/AuthContext';
import { colors } from '../theme';
import { Loader } from '../components/ui';
import LoginScreen from '../screens/LoginScreen';
import ForgotPasswordScreen from '../screens/ForgotPasswordScreen';
import RegisterScreen from '../screens/RegisterScreen';
import VerifyEmailScreen from '../screens/VerifyEmailScreen';
import CreateAccountScreen from '../screens/client/CreateAccountScreen';
import MoreScreen from '../screens/common/MoreScreen';

// Client app (single role; IB folded in)
import ClientShell from '../screens/client/ClientShell';
import TransactionsScreen from '../screens/client/TransactionsScreen';
import MoneyForm from '../screens/client/MoneyForm';
import TransferScreen from '../screens/client/TransferScreen';
import NotificationsScreen from '../screens/client/NotificationsScreen';
import TicketsScreen from '../screens/client/TicketsScreen';
import IbAreaScreen from '../screens/client/modules/IbAreaScreen';
import CopyTradingScreen from '../screens/client/modules/CopyTradingScreen';
import PammScreen from '../screens/client/modules/PammScreen';
import TransferHistoryScreen from '../screens/client/modules/TransferHistoryScreen';
import KycUploadScreen from '../screens/client/modules/KycUploadScreen';
import AccountDetailScreen from '../screens/client/AccountDetailScreen';
import TradingHistoryScreen from '../screens/client/TradingHistoryScreen';
import PerformanceScreen from '../screens/client/PerformanceScreen';
import TradeTerminalScreen from '../screens/client/TradeTerminalScreen';
import PositionsScreen from '../screens/client/PositionsScreen';
import InstrumentDetailScreen from '../screens/client/InstrumentDetailScreen';
import CalculatorsScreen from '../screens/client/CalculatorsScreen';
import AlertsScreen from '../screens/client/AlertsScreen';
import NewsScreen from '../screens/client/NewsScreen';
import CalendarScreen from '../screens/client/CalendarScreen';
import SignalsScreen from '../screens/client/SignalsScreen';
import RewardsScreen from '../screens/client/RewardsScreen';
import ContestsScreen from '../screens/client/ContestsScreen';
import AcademyScreen, { AcademyLessonScreen } from '../screens/client/AcademyScreen';
import BecomeProviderScreen from '../screens/client/BecomeProviderScreen';
import FundingScreen from '../screens/client/FundingScreen';
import ExchangeScreen from '../screens/client/ExchangeScreen';
import SavedMethodsScreen from '../screens/client/SavedMethodsScreen';
import TradingViewScreen from '../screens/client/TradingViewScreen';
import EditProfileScreen from '../screens/client/EditProfileScreen';
import PromotionsScreen from '../screens/client/PromotionsScreen';
import StatementScreen from '../screens/client/StatementScreen';
import LiveChatScreen from '../screens/client/LiveChatScreen';
import SecurityScreen from '../screens/client/modules/SecurityScreen';
import DocumentsScreen from '../screens/client/modules/DocumentsScreen';
import ReferralScreen from '../screens/client/modules/ReferralScreen';
import HelpScreen from '../screens/client/modules/HelpScreen';
import AnnouncementsScreen from '../screens/client/modules/AnnouncementsScreen';
import {
  IbCommissionsScreen, IbCalculatorScreen, IbActivityScreen, IbLinksScreen,
  IbMaterialsScreen, IbReportsScreen, IbWithdrawalsScreen,
} from '../screens/client/modules/IbScreens';

const Stack = createNativeStackNavigator();

const navTheme = {
  ...DefaultTheme,
  colors: { ...DefaultTheme.colors, background: colors.bg, card: '#fff', text: colors.fg, border: colors.border, primary: colors.primary },
};

const screenOpts = {
  headerStyle: { backgroundColor: '#fff' },
  headerTitleStyle: { color: colors.fg, fontWeight: '800' },
  headerShadowVisible: false,
  headerTintColor: colors.accent,
  contentStyle: { backgroundColor: colors.bg },
};

export default function RootNavigator() {
  const { booting, role } = useAuth();
  if (booting) return <Loader text="Starting…" />;
  const authed = !!role;

  return (
    <NavigationContainer theme={navTheme}>
      <Stack.Navigator screenOptions={screenOpts}>
        {!authed ? (
          <>
            <Stack.Screen name="Login" component={LoginScreen} options={{ headerShown: false }} />
            <Stack.Screen name="Register" component={RegisterScreen} options={{ headerShown: false }} />
            <Stack.Screen name="VerifyEmail" component={VerifyEmailScreen} options={{ headerShown: false }} />
            <Stack.Screen name="ForgotPassword" component={ForgotPasswordScreen} options={{ headerShown: false }} />
          </>
        ) : (
          <>
            <Stack.Screen name="ClientHome" component={ClientShell} options={{ headerShown: false }} />
            <Stack.Screen name="Deposit" options={{ title: 'Deposit' }}>{(p) => <MoneyForm {...p} mode="deposit" />}</Stack.Screen>
            <Stack.Screen name="Withdraw" options={{ title: 'Withdraw' }}>{(p) => <MoneyForm {...p} mode="withdraw" />}</Stack.Screen>
            <Stack.Screen name="Transfer" component={TransferScreen} options={{ title: 'Internal Transfer' }} />
            <Stack.Screen name="TransferHistory" component={TransferHistoryScreen} options={{ title: 'Transfer History' }} />
            <Stack.Screen name="Activity" component={TransactionsScreen} options={{ title: 'Transaction History' }} />
            <Stack.Screen name="Notifications" component={NotificationsScreen} options={{ title: 'Notifications' }} />
            <Stack.Screen name="Tickets" component={TicketsScreen} options={{ title: 'Support' }} />
            <Stack.Screen name="IbArea" component={IbAreaScreen} options={{ title: 'IB Dashboard' }} />
            <Stack.Screen name="CopyTrading" component={CopyTradingScreen} options={{ title: 'Copy Trading' }} />
            <Stack.Screen name="Pamm" component={PammScreen} options={{ title: 'PAMM' }} />
            <Stack.Screen name="KycUpload" component={KycUploadScreen} options={{ title: 'Verify Identity' }} />
            <Stack.Screen name="AccountDetail" component={AccountDetailScreen} options={{ title: 'Account' }} />
            <Stack.Screen name="CreateAccount" component={CreateAccountScreen} options={{ title: 'Open Account' }} />
            <Stack.Screen name="TradingHistory" component={TradingHistoryScreen} options={{ title: 'History' }} />
            <Stack.Screen name="Performance" component={PerformanceScreen} options={{ title: 'Performance' }} />
            <Stack.Screen name="TradeTerminal" component={TradeTerminalScreen} options={{ title: 'New Order' }} />
            <Stack.Screen name="Positions" component={PositionsScreen} options={{ title: 'Open Positions' }} />
            <Stack.Screen name="InstrumentDetail" component={InstrumentDetailScreen} options={{ title: 'Instrument' }} />
            <Stack.Screen name="Calculators" component={CalculatorsScreen} options={{ title: 'Calculators' }} />
            <Stack.Screen name="Alerts" component={AlertsScreen} options={{ title: 'Price Alerts' }} />
            <Stack.Screen name="News" component={NewsScreen} options={{ title: 'Market News' }} />
            <Stack.Screen name="Calendar" component={CalendarScreen} options={{ title: 'Economic Calendar' }} />
            <Stack.Screen name="Signals" component={SignalsScreen} options={{ title: 'Signals & Bias' }} />
            <Stack.Screen name="Rewards" component={RewardsScreen} options={{ title: 'Rewards & Loyalty' }} />
            <Stack.Screen name="Contests" component={ContestsScreen} options={{ title: 'Contests' }} />
            <Stack.Screen name="Academy" component={AcademyScreen} options={{ title: 'Academy' }} />
            <Stack.Screen name="AcademyLesson" component={AcademyLessonScreen} options={{ title: 'Lesson' }} />
            <Stack.Screen name="BecomeProvider" component={BecomeProviderScreen} options={{ title: 'Strategy Provider' }} />
            <Stack.Screen name="Funding" component={FundingScreen} options={{ title: 'Deposit' }} />
            <Stack.Screen name="Exchange" component={ExchangeScreen} options={{ title: 'Currency Exchange' }} />
            <Stack.Screen name="SavedMethods" component={SavedMethodsScreen} options={{ title: 'Payment Methods' }} />
            <Stack.Screen name="TradingView" component={TradingViewScreen} options={{ title: 'Advanced Chart' }} />
            <Stack.Screen name="EditProfile" component={EditProfileScreen} options={{ title: 'Personal Details' }} />
            <Stack.Screen name="Promotions" component={PromotionsScreen} options={{ title: 'Promotions' }} />
            <Stack.Screen name="Statement" component={StatementScreen} options={{ title: 'Statement' }} />
            <Stack.Screen name="LiveChat" component={LiveChatScreen} options={{ title: 'Live Support' }} />
            <Stack.Screen name="Security" component={SecurityScreen} options={{ title: 'Security' }} />
            <Stack.Screen name="Documents" component={DocumentsScreen} options={{ title: 'Documents' }} />
            <Stack.Screen name="Referral" component={ReferralScreen} options={{ title: 'Refer a Friend' }} />
            <Stack.Screen name="Help" component={HelpScreen} options={{ title: 'Help Center' }} />
            <Stack.Screen name="Announcements" component={AnnouncementsScreen} options={{ title: 'Announcements' }} />
            <Stack.Screen name="IbCommissions" component={IbCommissionsScreen} options={{ title: 'Commissions' }} />
            <Stack.Screen name="IbActivity" component={IbActivityScreen} options={{ title: 'Client Activity' }} />
            <Stack.Screen name="IbLinks" component={IbLinksScreen} options={{ title: 'Referral Links' }} />
            <Stack.Screen name="IbCalculator" component={IbCalculatorScreen} options={{ title: 'Calculator' }} />
            <Stack.Screen name="IbReports" component={IbReportsScreen} options={{ title: 'Reports' }} />
            <Stack.Screen name="IbMaterials" component={IbMaterialsScreen} options={{ title: 'Marketing' }} />
            <Stack.Screen name="IbWithdrawals" component={IbWithdrawalsScreen} options={{ title: 'Withdrawals' }} />
            <Stack.Screen name="Profile" component={MoreScreen} options={{ title: 'Settings' }} />
          </>
        )}
      </Stack.Navigator>
    </NavigationContainer>
  );
}
