'use strict';
// MT5 API client — thin wrapper around the existing REST API at port 5199

const axios = require('axios');

const MT5_URL = process.env.MT5_API_URL || 'http://localhost:5199';
const MT5_KEY = process.env.MT5_API_KEY  || 'K-Z8OuJa';

const client = axios.create({
  baseURL: MT5_URL,
  timeout: 5000,
  headers: { 'X-Api-Key': MT5_KEY, 'Content-Type': 'application/json' },
});

async function getAccount(login) {
  try {
    const { data } = await client.get(`/api/account/${login}`);
    return data;
  } catch { return null; }
}

async function getPositions(login) {
  try {
    const { data } = await client.get(`/api/position/${login}`);
    return data?.positions ?? data?.data ?? [];
  } catch { return []; }
}

async function getSymbolPrice(symbol) {
  try {
    const { data } = await client.get(`/api/symbol/${symbol}`);
    return data;
  } catch { return null; }
}

async function getSymbols() {
  try {
    const { data } = await client.get('/api/symbols');
    return data?.symbols ?? data?.data ?? [];
  } catch { return []; }
}

async function placeOrder(payload) {
  const { data } = await client.post('/api/Trade/open', payload);
  return data;
}

async function closePosition(ticket, login, volume) {
  const { data } = await client.post('/api/Trade/close', { ticket, login, volume });
  return data;
}

async function modifyPosition(ticket, login, sl, tp) {
  const { data } = await client.post('/api/Trade/modify', { ticket, login, sl, tp });
  return data;
}

module.exports = { getAccount, getPositions, getSymbolPrice, getSymbols, placeOrder, closePosition, modifyPosition };
