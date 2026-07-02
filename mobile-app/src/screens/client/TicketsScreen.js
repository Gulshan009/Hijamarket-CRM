import React, { useState } from 'react';
import { View, Text, TouchableOpacity, Modal } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Badge, Empty, Button, Field } from '../../components/ui';
import { useFetch } from '../../hooks';
import { api } from '../../api';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

export default function TicketsScreen() {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/client/tickets');
  const [open, setOpen] = useState(false);
  if (loading) return <Loader />;
  const items = data || [];

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: space.lg }}>
        <Title>Support</Title>
        <Button title="New" icon="＋" onPress={() => setOpen(true)} style={{ height: 40, paddingHorizontal: 16 }} />
      </View>

      {items.length === 0 ? <Empty icon="💬" text="No support tickets" /> : null}
      {items.map((t) => (
        <Card key={t.id} style={{ marginBottom: space.sm }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' }}>
            <Text style={{ color: colors.fg, fontWeight: '700', flex: 1, marginRight: 8 }}>{t.subject}</Text>
            <Badge label={t.status} />
          </View>
          <Subtle style={{ marginTop: 4, textTransform: 'capitalize' }}>
            {t.department} · {t.priority} priority
          </Subtle>
        </Card>
      ))}

      <NewTicketModal visible={open} onClose={() => setOpen(false)} onCreated={() => { setOpen(false); refetch(); }} />
    </Screen>
  );
}

function NewTicketModal({ visible, onClose, onCreated }) {
  const { colors } = useTheme();
  const [subject, setSubject] = useState('');
  const [message, setMessage] = useState('');
  const [dept, setDept] = useState('general');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const depts = ['general', 'financial', 'technical', 'kyc'];

  async function submit() {
    setError('');
    if (!subject || !message) { setError('Subject and message are required'); return; }
    setBusy(true);
    try {
      await api.post('/client/tickets', { subject, message, department: dept, priority: 'medium' });
      setSubject(''); setMessage('');
      onCreated();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  return (
    <Modal visible={visible} animationType="slide" transparent onRequestClose={onClose}>
      <View style={{ flex: 1, backgroundColor: '#000a', justifyContent: 'flex-end' }}>
        <View style={{ backgroundColor: colors.bg2, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, padding: space.xl }}>
          <Title style={{ marginBottom: space.lg }}>New Ticket</Title>
          <Field label="Subject" value={subject} onChangeText={setSubject} placeholder="Brief summary" />
          <Subtle>Department</Subtle>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 8, marginBottom: space.md }}>
            {depts.map((d) => {
              const on = d === dept;
              return (
                <TouchableOpacity key={d} onPress={() => setDept(d)}
                  style={{ paddingHorizontal: 14, paddingVertical: 8, borderRadius: radius.pill, borderWidth: 1,
                    borderColor: on ? colors.primary : colors.border, backgroundColor: on ? colors.primary + '22' : 'transparent' }}>
                  <Text style={{ color: on ? colors.primary : colors.fg2, textTransform: 'capitalize', fontWeight: '600' }}>{d}</Text>
                </TouchableOpacity>
              );
            })}
          </View>
          <Field label="Message" value={message} onChangeText={setMessage} placeholder="Describe your issue"
            multiline numberOfLines={4} style={{ minHeight: 90, textAlignVertical: 'top' }} />
          {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
          <Button title="Submit Ticket" loading={busy} onPress={submit} />
          <Button title="Cancel" variant="ghost" onPress={onClose} />
        </View>
      </View>
    </Modal>
  );
}
