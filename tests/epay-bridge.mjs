import assert from 'node:assert/strict'
import { once } from 'node:events'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { createInterface } from 'node:readline'
import { pathToFileURL } from 'node:url'

const source = process.env.STAPLEPORT_EPAY_PATH
const { gateway } = await import(pathToFileURL(join(source, 'gateway.js')))
const { configuration } = await import(pathToFileURL(join(source, 'protocol.js')))
const lines = createInterface({ input: process.stdin })[Symbol.asyncIterator]()
const read = async () => JSON.parse((await lines.next()).value)
const write = data => console.log(JSON.stringify(data))
const { fields, key, scenario } = await read()
const treasury = '0x' + '2'.repeat(40)
const address = '0x' + '1'.repeat(40)
const dir = mkdtempSync(join(tmpdir(), 'pnlcs-epay-'))
let app

try {
  const cfg = configuration({
    EPAY_PID: '72', EPAY_NETWORK: 'bsc', EPAY_TREASURY: treasury, EPAY_KEY: key,
    EPAY_DB: join(dir, 'test.sqlite'), EPAY_ORIGIN: 'https://pay.example.org',
    EPAY_NOTIFY_URL: fields.notify_url, EPAY_CHECKOUT_URL: fields.notify_url, EPAY_RETURN_URL: fields.return_url
  })
  let now = Date.now()
  let issued = 0
  let notifications = 0
  let result = { paid: false, status: 'pending', paymentObserved: false }
  // The bridge runs on loopback. Its merchant HTTP payloads go through the PNLCS test client.
  app = gateway(cfg, {
    async createOrder({ channel, amount }) {
      issued++
      return {
        id: 'pn-id', network: cfg.network, address, channel, amount, treasury, expiresAt: now + 600000,
        symbol: 'USDT', token: cfg.market.token, chainId: cfg.market.chainId, decimals: cfg.market.decimals, hub: cfg.market.hub
      }
    },
    async checkOrder() { return result }
  }, {
    now: () => now,
    async preflight(url, body) {
      assert.equal(url.href, cfg.checkout)
      write({ type: 'preflight', body })
      return read()
    },
    async deliver(url) {
      notifications++
      write({ type: 'callback', path: url.pathname + url.search })
      for (;;) {
        const data = await read()
        if (typeof data === 'string') return data === 'success'
        const response = await post('/api.php', data)
        write(await response.json())
      }
    }
  })
  app.server.listen(0, '127.0.0.1')
  await once(app.server, 'listening')
  const base = 'http://127.0.0.1:' + app.server.address().port
  const post = (path, data) => fetch(base + path, { method: 'POST', body: new URLSearchParams(data), redirect: 'manual' })
  async function submit() {
    const response = await post('/submit.php', fields)
    assert.equal(response.status, 303)
    return new URL(response.headers.get('location')).pathname
  }
  const page = await submit()
  const copy = async () => (await fetch(base + page + '?copy')).json()
  assert.deepEqual(await copy(), { payable: true, address })
  write({ type: 'seen' })
  if (scenario === 'stale') {
    assert.deepEqual(await copy(), { payable: false })
    result = { paid: true, status: 'paid', paymentObserved: true }
    now += 31000
    await app.tick()
    assert.equal(notifications, 0)
  } else {
    result.paymentObserved = true
    assert.deepEqual(await copy(), { payable: false })
    assert.equal(await submit(), page)
    result.paymentObserved = false
    now += 31000
    assert.deepEqual(await copy(), { payable: false })
    result = { paid: true, status: 'paid', paymentObserved: true }
    now += 31000
    await app.tick()
    assert.equal(notifications, 1)
    assert.deepEqual(await copy(), { payable: false })
  }
  assert.equal(issued, 1)
  write({ type: 'ok' })
} finally {
  await app?.close()
  rmSync(dir, { recursive: true, force: true })
  process.stdin.destroy()
}
