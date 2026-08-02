/**
 * Minimal persistent store mapping Paygate order_id -> Zid order.
 *
 * Flat-file JSON store for this private reference implementation. Swap for a
 * real DB (Postgres/Redis) if volume grows; the interface is deliberately tiny.
 *
 * Unlike the Salla bridge we do not store per-merchant OAuth tokens here:
 * this is a single-store private integration — the Authorization + manager
 * tokens live in env/config. Refreshed manager tokens, if any, are kept in
 * memory (see zid.ts).
 */

import { promises as fs } from 'fs';
import * as path from 'path';

export interface OrderLink {
  paygateOrderId: string;  // order_id we send to Paygate (unique, our key)
  zidOrderId: string;      // Zid order id
  checkoutUrl?: string;    // hosted Paygate checkout URL for /pay/:orderId redirects
  status?: 'pending' | 'paid';
}

interface Db {
  orders: Record<string, OrderLink>; // by paygateOrderId
}

const FILE = process.env.STORE_FILE || path.join(__dirname, '..', 'data', 'store.json');

async function read(): Promise<Db> {
  let raw: string;
  try {
    raw = await fs.readFile(FILE, 'utf8');
  } catch (e: any) {
    if (e?.code === 'ENOENT') return { orders: {} };
    throw e;
  }
  // Do NOT fall back to an empty DB on a corrupt file: the next write would
  // silently wipe all stored order links. Fail loudly instead.
  return JSON.parse(raw) as Db;
}

async function write(db: Db): Promise<void> {
  await fs.mkdir(path.dirname(FILE), { recursive: true });
  // Atomic replace: a crash mid-write must not leave truncated JSON behind
  // (read() deliberately fails loudly on corrupt files).
  const tmp = `${FILE}.tmp`;
  await fs.writeFile(tmp, JSON.stringify(db, null, 2), 'utf8');
  await fs.rename(tmp, FILE);
}

export async function saveOrderLink(link: OrderLink): Promise<void> {
  const db = await read();
  db.orders[link.paygateOrderId] = link;
  await write(db);
}

export async function getOrderLink(paygateOrderId: string): Promise<OrderLink | undefined> {
  const db = await read();
  return db.orders[paygateOrderId];
}
