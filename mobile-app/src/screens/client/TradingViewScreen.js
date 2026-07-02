import React, { useMemo } from 'react';
import { View, Text, StyleSheet, TouchableOpacity, Linking, Platform } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/**
 * Advanced charting via TradingView's free embeddable widget, shown in a WebView.
 * react-native-webview is loaded lazily so web/any build without it falls back to
 * opening the chart in the browser.
 */
let WebViewMod = null;
function getWebView() {
  if (WebViewMod !== null) return WebViewMod;
  try { WebViewMod = require('react-native-webview').WebView; } catch { WebViewMod = false; }
  return WebViewMod;
}

// Map a raw symbol to a TradingView symbol (best-effort by asset class).
function tvSymbol(sym) {
  const s = (sym || 'EURUSD').toUpperCase().replace(/[^A-Z0-9]/g, '');
  if (/^(XAU|XAG|XPT|XPD)/.test(s)) return 'OANDA:' + s;
  if (/(BTC|ETH|XRP|LTC|SOL|DOGE|BNB)/.test(s)) return 'BINANCE:' + s.replace('USD', 'USDT');
  if (/^(US30|US500|NAS100|USOIL|UK100|GER40|SPX)/.test(s)) return s;
  if (/^[A-Z]{6}$/.test(s)) return 'FX:' + s; // 6-letter FX pair
  return s;
}

function widgetHtml(symbol) {
  const tv = tvSymbol(symbol);
  return `<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1"/>
  <style>html,body,#tv{height:100%;margin:0;background:#fff}</style></head>
  <body><div id="tv"></div>
  <script src="https://s3.tradingview.com/tv.js"></script>
  <script>
    try {
      new TradingView.widget({
        autosize:true, symbol:${JSON.stringify(tv)}, interval:"60", timezone:"Etc/UTC",
        theme:"light", style:"1", locale:"en", toolbar_bg:"#fff", enable_publishing:false,
        hide_top_toolbar:false, hide_legend:false, allow_symbol_change:true, container_id:"tv"
      });
    } catch(e){ document.getElementById('tv').innerHTML='<p style="font-family:sans-serif;padding:20px;color:#64748b">Chart unavailable.</p>'; }
  </script></body></html>`;
}

export default function TradingViewScreen({ route }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const symbol = (route.params?.symbol || 'EURUSD').toUpperCase();
  const WebView = getWebView();
  const url = `https://www.tradingview.com/chart/?symbol=${encodeURIComponent(tvSymbol(symbol))}`;

  if (!WebView) {
    return (
      <SafeAreaView style={st.screen} edges={['left', 'right']}>
        <View style={st.fallback}>
          <Feather name="bar-chart-2" size={40} color={colors.fg3} />
          <Text style={st.fbTitle}>Advanced Chart</Text>
          <Text style={st.fbSub}>Open the full TradingView chart for {symbol} in your browser.</Text>
          <TouchableOpacity style={st.fbBtn} onPress={() => Linking.openURL(url)} activeOpacity={0.85}>
            <Feather name="external-link" size={16} color="#04140F" />
            <Text style={st.fbBtnTxt}>Open TradingView</Text>
          </TouchableOpacity>
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <WebView
        originWhitelist={['*']}
        source={{ html: widgetHtml(symbol) }}
        style={{ flex: 1, backgroundColor: colors.cardSolid }}
        startInLoadingState
        javaScriptEnabled
        domStorageEnabled
      />
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.cardSolid },
  fallback: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space.xl },
  fbTitle: { color: colors.fg, fontSize: 20, fontWeight: '800', marginTop: 14 },
  fbSub: { color: colors.fg2, fontSize: 14, textAlign: 'center', marginTop: 8, lineHeight: 20 },
  fbBtn: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: colors.primary, borderRadius: radius.md, paddingHorizontal: 22, paddingVertical: 13, marginTop: 22 },
  fbBtnTxt: { color: '#04140F', fontWeight: '700', fontSize: 15 },
});
