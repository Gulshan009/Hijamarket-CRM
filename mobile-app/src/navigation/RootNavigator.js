import React, { useMemo, Suspense } from 'react';
import { NavigationContainer, DefaultTheme, DarkTheme } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';

import { useAuth } from '../auth/AuthContext';
import { useTheme } from '../ThemeContext';
import { Loader } from '../components/ui';
import LoginScreen from '../screens/LoginScreen';

// Client home — needed immediately after auth, loaded eagerly.
import ClientShell from '../screens/client/ClientShell';

/**
 * Wrap a dynamic import in React.lazy + Suspense so secondary screens are
 * only evaluated when first navigated to, keeping app boot fast.
 */
function lazyScreen(factory) {
  const LazyComponent = React.lazy(factory);
  return function LazyScreen(props) {
    return (
      <Suspense fallback={<Loader />}>
        <LazyComponent {...props} />
      </Suspense>
    );
  };
}

// Auth screens (everything after the initial Login screen)
const ForgotPasswordScreen = lazyScreen(() => import('../screens/ForgotPasswordScreen'));
const RegisterScreen = lazyScreen(() => import('../screens/RegisterScreen'));
const VerifyEmailScreen = lazyScreen(() => import('../screens/VerifyEmailScreen'));

// Client app (single role; IB folded in)
const CreateAccountScreen = lazyScreen(() => import('../screens/client/CreateAccountScreen'));
const MoreScreen = lazyScreen(() => import('../screens/common/MoreScreen'));
const TransactionsScreen = lazyScreen(() => import('../screens/client/TransactionsScreen'));
const MoneyForm = lazyScreen(() => import('../screens/client/MoneyForm'));
const TransferScreen = lazyScreen(() => import('../screens/client/TransferScreen'));
const NotificationsScreen = lazyScreen(() => import('../screens/client/NotificationsScreen'));
const TicketsScreen = lazyScreen(() => import('../screens/client/TicketsScreen'));
const IbAreaScreen = lazyScreen(() => import('../screens/client/modules/IbAreaScreen'));
const CopyTradingScreen = lazyScreen(() => import('../screens/client/modules/CopyTradingScreen'));
const PammScreen = lazyScreen(() => import('../screens/client/modules/PammScreen'));
const TransferHistoryScreen = lazyScreen(() => import('../screens/client/modules/TransferHistoryScreen'));
const KycUploadScreen = lazyScreen(() => import('../screens/client/modules/KycUploadScreen'));
const AccountDetailScreen = lazyScreen(() => import('../screens/client/AccountDetailScreen'));
const TradingHistoryScreen = lazyScreen(() => import('../screens/client/TradingHistoryScreen'));
const PerformanceScreen = lazyScreen(() => import('../screens/client/PerformanceScreen'));
const TradeTerminalScreen = lazyScreen(() => import('../screens/client/TradeTerminalScreen'));
const PositionsScreen = lazyScreen(() => import('../screens/client/PositionsScreen'));
const InstrumentDetailScreen = lazyScreen(() => import('../screens/client/InstrumentDetailScreen'));
const CalculatorsScreen = lazyScreen(() => import('../screens/client/CalculatorsScreen'));
const AlertsScreen = lazyScreen(() => import('../screens/client/AlertsScreen'));
const NewsScreen = lazyScreen(() => import('../screens/client/NewsScreen'));
const CalendarScreen = lazyScreen(() => import('../screens/client/CalendarScreen'));
const SignalsScreen = lazyScreen(() => import('../screens/client/SignalsScreen'));
const RewardsScreen = lazyScreen(() => import('../screens/client/RewardsScreen'));
const ContestsScreen = lazyScreen(() => import('../screens/client/ContestsScreen'));
const AcademyScreen = lazyScreen(() => import('../screens/client/AcademyScreen'));
const AcademyLessonScreen = lazyScreen(() => import('../screens/client/AcademyScreen').then((m) => ({ default: m.AcademyLessonScreen })));
const BecomeProviderScreen = lazyScreen(() => import('../screens/client/BecomeProviderScreen'));
const FundingScreen = lazyScreen(() => import('../screens/client/FundingScreen'));
const ExchangeScreen = lazyScreen(() => import('../screens/client/ExchangeScreen'));
const SavedMethodsScreen = lazyScreen(() => import('../screens/client/SavedMethodsScreen'));
const TradingViewScreen = lazyScreen(() => import('../screens/client/TradingViewScreen'));
const EditProfileScreen = lazyScreen(() => import('../screens/client/EditProfileScreen'));
const PromotionsScreen = lazyScreen(() => import('../screens/client/PromotionsScreen'));
const StatementScreen = lazyScreen(() => import('../screens/client/StatementScreen'));
const LiveChatScreen = lazyScreen(() => import('../screens/client/LiveChatScreen'));
const SecurityScreen = lazyScreen(() => import('../screens/client/modules/SecurityScreen'));
const DocumentsScreen = lazyScreen(() => import('../screens/client/modules/DocumentsScreen'));
const ReferralScreen = lazyScreen(() => import('../screens/client/modules/ReferralScreen'));
const HelpScreen = lazyScreen(() => import('../screens/client/modules/HelpScreen'));
const AnnouncementsScreen = lazyScreen(() => import('../screens/client/modules/AnnouncementsScreen'));
const IbCommissionsScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbCommissionsScreen })));
const IbCalculatorScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbCalculatorScreen })));
const IbActivityScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbActivityScreen })));
const IbLinksScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbLinksScreen })));
const IbMaterialsScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbMaterialsScreen })));
const IbReportsScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbReportsScreen })));
const IbWithdrawalsScreen = lazyScreen(() => import('../screens/client/modules/IbScreens').then((m) => ({ default: m.IbWithdrawalsScreen })));

const Stack = createNativeStackNavigator();

export default function RootNavigator() {
  const { booting, role } = useAuth();
  const { isLight, colors } = useTheme();

  const navTheme = useMemo(() => ({
    ...(isLight ? DefaultTheme : DarkTheme),
    dark: !isLight,
    colors: { ...(isLight ? DefaultTheme.colors : DarkTheme.colors), background: colors.bg, card: colors.cardSolid, text: colors.fg, border: colors.border, primary: colors.primary },
  }), [isLight, colors]);

  const screenOpts = useMemo(() => ({
    headerStyle: { backgroundColor: colors.cardSolid },
    headerTitleStyle: { color: colors.fg, fontWeight: '800' },
    headerShadowVisible: false,
    headerTintColor: colors.accent,
    contentStyle: { backgroundColor: colors.bg },
  }), [colors]);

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
