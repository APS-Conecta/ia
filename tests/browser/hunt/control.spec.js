// HUNT: a real failed sign-in, which the check at the end of the run must report.
const { expect, test } = require('@playwright/test')
const { ocs, person, remove } = require('../instance')

test('a sign-in with a wrong password', async () => {
	const who = person()
	expect((await ocs(who, 'GET', 'me')).status).toBe(200)
	expect((await ocs({ ...who, password: 'wrong' }, 'GET', 'me')).status).toBe(401)
	await remove(who.uid)
})
