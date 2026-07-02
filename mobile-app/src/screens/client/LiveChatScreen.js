import React, { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import {
  View, Text, TextInput, TouchableOpacity, StyleSheet, ScrollView, KeyboardAvoidingView, Platform, ActivityIndicator,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { api } from '../../api';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { useAuth } from '../../auth/AuthContext';

const SUBJECT = 'Live Chat';

/**
 * Live support chat backed by the ticket system: it finds (or creates) an open
 * "Live Chat" ticket and renders the thread as chat bubbles, polling for agent
 * replies every few seconds. No extra infrastructure — reuses tickets.
 */
export default function LiveChatScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { user } = useAuth();
  const [tid, setTid] = useState(null);
  const [messages, setMessages] = useState([]);
  const [text, setText] = useState('');
  const [loading, setLoading] = useState(true);
  const [sending, setSending] = useState(false);
  const scroller = useRef(null);

  // Find an existing open Live Chat ticket on mount.
  useEffect(() => {
    (async () => {
      try {
        const tickets = await api.get('/client/tickets');
        const chat = (tickets || []).find((t) => t.subject === SUBJECT && t.status !== 'closed');
        if (chat) { setTid(chat.id); await loadThread(chat.id); }
      } catch { /* ignore */ } finally { setLoading(false); }
    })();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const loadThread = useCallback(async (id) => {
    try {
      const res = await api.get(`/client/tickets/${id}`);
      setMessages(res?.messages || []);
      setTimeout(() => scroller.current?.scrollToEnd({ animated: true }), 50);
    } catch { /* ignore */ }
  }, []);

  // Poll for new agent replies while a thread exists.
  useEffect(() => {
    if (!tid) return;
    const i = setInterval(() => loadThread(tid), 4000);
    return () => clearInterval(i);
  }, [tid, loadThread]);

  async function send() {
    const body = text.trim();
    if (!body || sending) return;
    setSending(true); setText('');
    // optimistic bubble
    setMessages((m) => [...m, { id: 'tmp' + Date.now(), sender_type: 'client', message: body, created_at: new Date().toISOString(), _pending: true }]);
    setTimeout(() => scroller.current?.scrollToEnd({ animated: true }), 50);
    try {
      let id = tid;
      if (!id) {
        const res = await api.post('/client/tickets', { subject: SUBJECT, department: 'general', priority: 'medium', message: body });
        id = res?.data?.id; setTid(id);
      } else {
        await api.post(`/client/tickets/${id}/reply`, { message: body });
      }
      if (id) await loadThread(id);
    } catch {
      setMessages((m) => m.map((x) => (x._pending ? { ...x, _failed: true, _pending: false } : x)));
    } finally { setSending(false); }
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
        <View style={st.banner}>
          <View style={st.dot} />
          <Text style={st.bannerTxt}>Support is typically online during market hours · replies appear here</Text>
        </View>

        {loading ? (
          <View style={st.center}><ActivityIndicator color={colors.primary} /></View>
        ) : (
          <ScrollView ref={scroller} contentContainerStyle={{ padding: space.lg, paddingBottom: 20 }}>
            {messages.length === 0 ? (
              <View style={st.empty}>
                <Feather name="message-circle" size={34} color={colors.fg3} />
                <Text style={st.emptyTxt}>Start the conversation — send us a message and an agent will reply.</Text>
              </View>
            ) : messages.map((m) => {
              const mine = m.sender_type === 'client';
              return (
                <View key={m.id} style={[st.bubbleRow, { justifyContent: mine ? 'flex-end' : 'flex-start' }]}>
                  <View style={[st.bubble, mine ? st.mine : st.theirs]}>
                    <Text style={[st.msg, mine && { color: '#04140F' }]}>{m.message}</Text>
                    <Text style={[st.time, mine && { color: 'rgba(4,20,15,0.65)' }]}>
                      {m._failed ? 'Failed to send' : m._pending ? 'Sending…' : new Date(String(m.created_at).replace(' ', 'T')).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}
                    </Text>
                  </View>
                </View>
              );
            })}
          </ScrollView>
        )}

        <View style={st.inputBar}>
          <TextInput
            style={st.input}
            placeholder="Type a message…"
            placeholderTextColor={colors.fg3}
            value={text}
            onChangeText={setText}
            multiline
            onSubmitEditing={send}
          />
          <TouchableOpacity style={[st.sendBtn, { opacity: text.trim() ? 1 : 0.5 }]} onPress={send} disabled={!text.trim()}>
            <Feather name="send" size={18} color="#fff" />
          </TouchableOpacity>
        </View>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  banner: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: colors.greenDim, paddingHorizontal: space.lg, paddingVertical: 10 },
  dot: { width: 8, height: 8, borderRadius: 4, backgroundColor: colors.green },
  bannerTxt: { color: colors.fg2, fontSize: 12, flex: 1 },
  empty: { alignItems: 'center', paddingVertical: 60, paddingHorizontal: space.xl },
  emptyTxt: { color: colors.fg2, fontSize: 13, textAlign: 'center', marginTop: 12, lineHeight: 19 },
  bubbleRow: { flexDirection: 'row', marginBottom: space.sm },
  bubble: { maxWidth: '80%', borderRadius: 16, paddingHorizontal: 14, paddingVertical: 9 },
  mine: { backgroundColor: colors.primary, borderBottomRightRadius: 4 },
  theirs: { backgroundColor: colors.cardSolid, borderWidth: 1, borderColor: colors.border, borderBottomLeftRadius: 4 },
  msg: { color: colors.fg, fontSize: 14, lineHeight: 19 },
  time: { color: colors.fg3, fontSize: 10, marginTop: 4, alignSelf: 'flex-end' },
  inputBar: { flexDirection: 'row', alignItems: 'flex-end', gap: 8, padding: space.md, borderTopWidth: 1, borderTopColor: colors.border, backgroundColor: colors.cardSolid },
  input: { flex: 1, maxHeight: 120, backgroundColor: colors.bg, borderWidth: 1, borderColor: colors.borderIn, borderRadius: radius.lg, paddingHorizontal: 14, paddingTop: 10, paddingBottom: 10, color: colors.fg, fontSize: 15 },
  sendBtn: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
});
