// Load test: each virtual user behaves like one member with the market screen
// open. It loads the market, keeps a live feed, follows a share, refreshes its
// account every ten seconds, switches share now and then, and some of them
// trade a few shares at a time. Keep it in step with what web/src really requests.
//
//   k6 run -e BASE=http://host -e TOKENS=tokens.txt -e VUS=100 -e SECONDS=90 members.js
import http from 'k6/http'
import ws from 'k6/ws'
import { check, sleep } from 'k6'
import { SharedArray } from 'k6/data'
import { Counter, Trend } from 'k6/metrics'

const BASE = __ENV.BASE
const tokens = new SharedArray('tokens', () => open(__ENV.TOKENS).split('\n').filter((t) => t.trim()))
const VUS = Number(__ENV.VUS || 50)
const SECONDS = Number(__ENV.SECONDS || 90)
// Members arrive spread over this many seconds. Set RAMP=0 for the opening bell, everyone at once.
const RAMP = Number(__ENV.RAMP ?? 30)

export const options = {
  scenarios: { members: { executor: 'constant-vus', vus: VUS, duration: SECONDS + 's', gracefulStop: '10s' } },
  thresholds: {
    http_req_failed: ['rate<0.05'], 'http_req_duration{kind:page}': ['p(95)<4000'],
    // Named so each request type gets its own line in the summary.
    ...Object.fromEntries(['/market', '/market/:s/depth', '/market/:s/trades', '/market/:s/candles', '/me', '/news', '/portfolio', '/orders', '/pledges']
      .map((n) => [`http_req_duration{name:${n}}`, ['max>=0']])),
  },
  summaryTrendStats: ['med', 'p(95)', 'max'],
}
const orders = new Counter('orders_sent')
const feedTicks = new Counter('feed_messages')
const orderTime = new Trend('order_ms', true)

export default function () {
  const token = tokens[(__VU - 1) % tokens.length]
  const auth = { headers: { Authorization: 'Bearer ' + token, Accept: 'application/json', 'Content-Type': 'application/json' } }
  const get = (path, kind = 'page') => http.get(BASE + '/api/v1' + path, { ...auth, tags: { kind, name: path.replace(/\/\d{4}\//, '/:s/').split('?')[0] } })
  const trader = __VU % 3 === 0          // one member in three places orders
  if (__ITER > 0) return sleep(5)        // one visit per member per run
  sleep(Math.random() * RAMP)

  const market = get('/market')
  if (!check(market, { 'market loads': (r) => r.status === 200 })) { sleep(3); return }
  const companies = market.json('companies').filter((c) => c.status === 'trading' && c.last)
  let current = companies[Math.floor(Math.random() * companies.length)]
  const open = (c) => {
    get(`/market/${c.symbol}/depth`); get(`/market/${c.symbol}/trades?limit=40`)
    get(`/market/${c.symbol}/candles?interval=1d&limit=1000`)
  }
  get('/me'); get('/news'); get('/portfolio'); get('/orders?status=open'); get('/pledges')
  open(current)

  // The rest of the visit happens with the live feed open.
  const started = Date.now()
  ws.connect(BASE.replace('http', 'ws') + '/ws', {}, (socket) => {
    socket.on('open', () => {
      socket.send(JSON.stringify({ op: 'auth', token }))
      socket.send(JSON.stringify({ op: 'sub', ch: ['ticker', 'book:' + current.symbol, 'trades:' + current.symbol] }))
    })
    socket.on('message', () => feedTicks.add(1))
    let tick = 0
    socket.setInterval(() => {
      tick++
      // The page reloads the account every 30 seconds as a safety net; real
      // changes arrive through the live feed (see the order below).
      if (tick % 3 === 0) { get('/portfolio', 'poll'); get('/orders?status=open', 'poll') }
      if (tick % 2 === 0) {                       // every 20 seconds: look at another share
        current = companies[Math.floor(Math.random() * companies.length)]
        socket.send(JSON.stringify({ op: 'sub', ch: ['book:' + current.symbol, 'trades:' + current.symbol] }))
        open(current)
      }
      if (trader && tick % 3 === 0) {             // every 30 seconds: a small order at the market
        const side = tick % 6 === 0 ? 'sell' : 'buy'
        const res = http.post(BASE + '/api/v1/orders', JSON.stringify({ symbol: current.symbol, side, kind: 'market', qty: 1 + Math.floor(Math.random() * 5), tif: 'ioc' }),
          { ...auth, tags: { kind: 'order', name: '/orders' }, responseCallback: http.expectedStatuses(200, 201, 202, 422) })
        orders.add(1); orderTime.add(res.timings.duration)
        get('/portfolio', 'poll'); get('/orders?status=open', 'poll')   // what the page does when the order's result arrives
      }
      if (Date.now() - started > (SECONDS - RAMP - 12) * 1000) socket.close()
    }, 10000)
    socket.setTimeout(() => socket.close(), (SECONDS - RAMP) * 1000)
  })
  sleep(1)
}
