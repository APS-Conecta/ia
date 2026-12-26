// HUNT: logs each occ call and each client request with its start and its length, in the test run's own process.
const child = require('node:child_process')
const real = child.execFileSync
const log = (start, what) => console.log(`HUNT ${(start / 1000).toFixed(3)} +${((Date.now() - start) / 1000).toFixed(3)} ${what}`)
child.execFileSync = (file, args, options) => {
	const start = Date.now()
	try {
		return real(file, args, options)
	} finally {
		const at = args.indexOf('occ')
		log(start, at < 0 ? args.slice(-3).join(' ').slice(0, 90) : `occ ${args.slice(at + 1, at + 4).join(' ')}`)
	}
}
const ask = globalThis.fetch
globalThis.fetch = async (url, options) => {
	const start = Date.now()
	let status = 'lost'
	try {
		const response = await ask(url, options)
		status = response.status
		return response
	} finally {
		log(start, `${options?.method ?? 'GET'} ${new URL(url).pathname} ${status}`)
	}
}
