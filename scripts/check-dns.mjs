// Checks the public DNS of danau.sk against what it should be, and exits with an error when
// something differs. Run by .github/workflows/dns-watch.yml on a schedule, or by hand:
//   node scripts/check-dns.mjs
//
// Why: in November 2026 a wildcard record (*.danau.sk) was pointed at a foreign server and used
// for phishing for a month before anyone noticed. This notices within hours.
//
// When a record is changed on purpose, update EXPECTED below in the same change.

const DOMAIN = 'danau.sk'

const EXPECTED = {
  // the web hosting (Websupport)
  A: { [DOMAIN]: ['37.9.175.188'], [`www.${DOMAIN}`]: ['37.9.175.188'] },
  NS: ['ns1.websupport.sk.', 'ns2.websupport.sk.', 'ns3.websupport.sk.'],
  // mail is Microsoft 365
  MX: ['10 danau-sk.mail.protection.outlook.com.'],
  SPF: 'v=spf1 include:spf.protection.outlook.com -all',
  DMARC: 'v=DMARC1; p=quarantine',
}

// names that must not exist: a wildcard record would make every one of them resolve
const MUST_NOT_RESOLVE = [`dns-watch-${Date.now().toString(36)}`, 'test', 'api', 'dev', 'ftp', 'login', 'secure'].map(
  (n) => `${n}.${DOMAIN}`,
)

const TYPE = { A: 1, NS: 2, CNAME: 5, MX: 15, TXT: 16 }

/** One lookup over DNS-over-HTTPS; returns the answers of the asked type, sorted. */
async function resolve(name, type) {
  const url = `https://dns.google/resolve?name=${encodeURIComponent(name)}&type=${type}`
  for (let attempt = 1; ; attempt++) {
    try {
      const res = await fetch(url, { headers: { accept: 'application/dns-json' } })
      if (!res.ok) throw new Error(`HTTP ${res.status}`)
      const data = await res.json()
      return (data.Answer ?? [])
        .filter((a) => a.type === TYPE[type])
        .map((a) => a.data.replace(/^"|"$/g, ''))
        .sort()
    } catch (err) {
      if (attempt === 3) throw new Error(`lookup of ${name} ${type} failed: ${err.message}`)
      await new Promise((r) => setTimeout(r, attempt * 2000))
    }
  }
}

const same = (a, b) => a.length === b.length && a.every((v, i) => v === b[i])
const problems = []
const expect = (label, got, want) => {
  if (!same(got, [...want].sort())) problems.push(`${label}: expected ${JSON.stringify(want)}, found ${JSON.stringify(got)}`)
}

for (const [name, want] of Object.entries(EXPECTED.A)) expect(`${name} A`, await resolve(name, 'A'), want)
expect(`${DOMAIN} NS`, await resolve(DOMAIN, 'NS'), EXPECTED.NS)
expect(`${DOMAIN} MX`, await resolve(DOMAIN, 'MX'), EXPECTED.MX)

const spf = (await resolve(DOMAIN, 'TXT')).filter((t) => t.startsWith('v=spf1'))
expect(`${DOMAIN} SPF`, spf, [EXPECTED.SPF])
expect(`_dmarc.${DOMAIN} TXT`, await resolve(`_dmarc.${DOMAIN}`, 'TXT'), [EXPECTED.DMARC])

for (const name of MUST_NOT_RESOLVE) {
  const found = [...(await resolve(name, 'A')), ...(await resolve(name, 'CNAME'))]
  if (found.length) problems.push(`${name} should not exist but resolves to ${JSON.stringify(found)} (wildcard or unknown record)`)
}

if (problems.length) {
  console.error(`DNS of ${DOMAIN} differs from what is expected:\n- ${problems.join('\n- ')}`)
  console.error('\nIf nobody changed it on purpose, treat it as an incident: check the DNS records and the account at the registrar.')
  process.exit(1)
}
console.log(`DNS of ${DOMAIN} is as expected (${new Date().toISOString()}).`)
