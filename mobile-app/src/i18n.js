import React, { createContext, useContext, useState, useCallback, useEffect } from 'react';
import { storage } from './storage';

/**
 * Lightweight i18n. t(key) returns the active language's string, falling back to
 * English, then to the key itself — so screens that aren't fully translated keep
 * working. Add languages by extending DICT; add keys as screens are localised.
 */
const STORAGE_KEY = 'fx_lang';

export const LANGUAGES = [
  { code: 'en', label: 'English' },
  { code: 'es', label: 'Español' },
  { code: 'hi', label: 'हिन्दी' },
  { code: 'ar', label: 'العربية', rtl: true },
];

const DICT = {
  en: {
    'common.cancel': 'Cancel', 'common.save': 'Save', 'common.done': 'Done', 'common.retry': 'Retry',
    'common.loading': 'Loading…', 'common.search': 'Search…',
    'nav.dashboard': 'Dashboard', 'nav.accounts': 'Accounts', 'nav.trade': 'Trade', 'nav.funds': 'Funds', 'nav.more': 'More',
    'login.welcome': 'Welcome back', 'login.signin': 'Sign in to {app}', 'login.email': 'Email Address',
    'login.password': 'Password', 'login.forgot': 'Forgot Password?', 'login.cta': 'LOG IN',
    'login.bio': 'Unlock with biometrics', 'login.noacct': "Don't have an account? ", 'login.signup': 'Sign up',
    'more.account': 'Account', 'more.changePw': 'Change password', 'more.biometric': 'Biometric login',
    'more.language': 'Language', 'more.logout': 'Log Out',
    'trade.buy': 'BUY', 'trade.sell': 'SELL', 'trade.newOrder': 'New Order', 'trade.closeAll': 'Close All',
  },
  es: {
    'common.cancel': 'Cancelar', 'common.save': 'Guardar', 'common.done': 'Listo', 'common.retry': 'Reintentar',
    'common.loading': 'Cargando…', 'common.search': 'Buscar…',
    'nav.dashboard': 'Panel', 'nav.accounts': 'Cuentas', 'nav.trade': 'Operar', 'nav.funds': 'Fondos', 'nav.more': 'Más',
    'login.welcome': 'Bienvenido de nuevo', 'login.signin': 'Inicia sesión en {app}', 'login.email': 'Correo electrónico',
    'login.password': 'Contraseña', 'login.forgot': '¿Olvidaste tu contraseña?', 'login.cta': 'INICIAR SESIÓN',
    'login.bio': 'Desbloquear con biometría', 'login.noacct': '¿No tienes una cuenta? ', 'login.signup': 'Regístrate',
    'more.account': 'Cuenta', 'more.changePw': 'Cambiar contraseña', 'more.biometric': 'Acceso biométrico',
    'more.language': 'Idioma', 'more.logout': 'Cerrar sesión',
    'trade.buy': 'COMPRAR', 'trade.sell': 'VENDER', 'trade.newOrder': 'Nueva orden', 'trade.closeAll': 'Cerrar todo',
  },
  hi: {
    'common.cancel': 'रद्द करें', 'common.save': 'सहेजें', 'common.done': 'पूर्ण', 'common.retry': 'पुनः प्रयास',
    'common.loading': 'लोड हो रहा है…', 'common.search': 'खोजें…',
    'nav.dashboard': 'डैशबोर्ड', 'nav.accounts': 'खाते', 'nav.trade': 'ट्रेड', 'nav.funds': 'फंड', 'nav.more': 'और',
    'login.welcome': 'वापसी पर स्वागत है', 'login.signin': '{app} में साइन इन करें', 'login.email': 'ईमेल पता',
    'login.password': 'पासवर्ड', 'login.forgot': 'पासवर्ड भूल गए?', 'login.cta': 'लॉग इन',
    'login.bio': 'बायोमेट्रिक से अनलॉक करें', 'login.noacct': 'खाता नहीं है? ', 'login.signup': 'साइन अप',
    'more.account': 'खाता', 'more.changePw': 'पासवर्ड बदलें', 'more.biometric': 'बायोमेट्रिक लॉगिन',
    'more.language': 'भाषा', 'more.logout': 'लॉग आउट',
    'trade.buy': 'खरीदें', 'trade.sell': 'बेचें', 'trade.newOrder': 'नया ऑर्डर', 'trade.closeAll': 'सभी बंद करें',
  },
  ar: {
    'common.cancel': 'إلغاء', 'common.save': 'حفظ', 'common.done': 'تم', 'common.retry': 'إعادة المحاولة',
    'common.loading': 'جارٍ التحميل…', 'common.search': 'بحث…',
    'nav.dashboard': 'لوحة', 'nav.accounts': 'الحسابات', 'nav.trade': 'تداول', 'nav.funds': 'الأموال', 'nav.more': 'المزيد',
    'login.welcome': 'مرحبًا بعودتك', 'login.signin': 'سجّل الدخول إلى {app}', 'login.email': 'البريد الإلكتروني',
    'login.password': 'كلمة المرور', 'login.forgot': 'نسيت كلمة المرور؟', 'login.cta': 'تسجيل الدخول',
    'login.bio': 'الفتح بالبصمة', 'login.noacct': 'ليس لديك حساب؟ ', 'login.signup': 'إنشاء حساب',
    'more.account': 'الحساب', 'more.changePw': 'تغيير كلمة المرور', 'more.biometric': 'الدخول بالبصمة',
    'more.language': 'اللغة', 'more.logout': 'تسجيل الخروج',
    'trade.buy': 'شراء', 'trade.sell': 'بيع', 'trade.newOrder': 'أمر جديد', 'trade.closeAll': 'إغلاق الكل',
  },
};

let current = 'en';

export function translate(key, vars) {
  let s = (DICT[current] && DICT[current][key]) ?? DICT.en[key] ?? key;
  if (vars) for (const k in vars) s = s.replace(`{${k}}`, vars[k]);
  return s;
}

const I18nContext = createContext({ lang: 'en', t: translate, setLang: () => {} });
export const useI18n = () => useContext(I18nContext);

export function I18nProvider({ children }) {
  const [lang, setLangState] = useState('en');

  useEffect(() => { storage.get(STORAGE_KEY).then((v) => { if (v && DICT[v]) { current = v; setLangState(v); } }); }, []);

  const setLang = useCallback(async (code) => {
    if (!DICT[code]) return;
    current = code;
    setLangState(code);
    await storage.set(STORAGE_KEY, code);
  }, []);

  // Re-bind t to lang so consumers re-render on change.
  const t = useCallback((key, vars) => translate(key, vars), [lang]); // eslint-disable-line react-hooks/exhaustive-deps

  return <I18nContext.Provider value={{ lang, t, setLang }}>{children}</I18nContext.Provider>;
}
