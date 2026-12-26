// HUNT: the first and the second request of a fresh account, and what the session of a removed account gets.
const { expect, test } = require('@playwright/test')
const { execFileSync } = require('node:child_process')
const { BASE, failedSignIns, login, occ, ocs, person, remove } = require('../instance')

const timed = async (who) => {
	const start = Date.now()
	const { status } = await ocs(who, 'GET', 'me')
	return `${((Date.now() - start) / 1000).toFixed(2)} s (${status})`
}

for (const [skeleton, cpus] of [['as shipped', '4'], ['as shipped', '0.5'], ['none', '4']]) {
	test(`GET me of fresh accounts, example files ${skeleton}, ${cpus} processors`, async () => {
		execFileSync('docker', ['update', '--cpus', cpus, 'ia-dev-nextcloud-1'])
		if (skeleton === 'none') {
			occ(['config:system:set', 'skeletondirectory', '--value='])
			occ(['config:system:set', 'templatedirectory', '--value='])
			await new Promise((resolve) => setTimeout(resolve, 65_000))
		}
		try {
			for (let k = 0; k < 8; k++) {
				const who = person()
				console.log(`PROBE269 skeleton=${skeleton} cpus=${cpus} first=${await timed(who)} second=${await timed(who)} third=${await timed(who)}`)
				remove(who.uid)
			}
		} finally {
			execFileSync('docker', ['update', '--cpus', '4', 'ia-dev-nextcloud-1'])
			occ(['config:system:delete', 'skeletondirectory'])
			occ(['config:system:delete', 'templatedirectory'])
		}
	})
}

test('the session of a removed account', async ({ context, page }) => {
	const start = Math.floor(Date.now() / 1000)
	const who = person()
	await login(page, who, '#escriba')
	await expect(page.getByRole('button', { name: 'Nueva acta' }).or(page.getByRole('link', { name: 'Nueva acta' }))).toBeVisible()
	await page.goto('about:blank')
	const ask = async () => (await context.request.get(`${BASE}/ocs/v2.php/apps/ia/api/v1/meetings`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' }, maxRedirects: 0 })).status()
	console.log(`PROBE277 before the removal: ${await ask()}, attempts ${failedSignIns(start).length}`)
	remove(who.uid)
	const removed = Date.now()
	for (let k = 0; k < 8; k++) {
		const status = await ask()
		console.log(`PROBE277 ${((Date.now() - removed) / 1000).toFixed(1)} s after the removal: ${status}, attempts ${failedSignIns(start).length}`)
		await new Promise((resolve) => setTimeout(resolve, 2_000))
	}
	execFileSync('docker', ['compose', '-f', 'compose.dev.yaml', '-p', 'ia-dev', 'exec', '-T', 'db', 'psql', '-U', 'nextcloud', '-d', 'nextcloud', '-c', 'DELETE FROM oc_bruteforce_attempts'])
})
