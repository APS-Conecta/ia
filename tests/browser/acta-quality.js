// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The Acta quality check's run (APS-Conecta/ia#67), at seam 2 before a release: each synthetic
// meeting tools/acta-quality/generate.py voices is recorded through «IA»'s page as a Secretario de
// actas records one, its Asistentes typed in the header, and its Acta is saved as
// <out>/actas/<slug>.odt for tools/acta-quality/compare.php. Nothing here judges the Acta:
// compare.php reports found versus expected, and the pass mark is the quality check's (spec ia#53).
// Only acta-quality.config.js runs this file.

const fs = require('node:fs')
const path = require('node:path')
const { DESTINATION, begin, end, expect, fill, seconds, settled, shown, test, timer } = require('./escriba')
const { download, login } = require('./instance')

/** Milliseconds the Model may take to write the Acta of a whole meeting on the build box's CPU. */
const ACTA_WAIT = 30 * 60_000

test('the meeting records through the page, and its Acta lands in the Destination and is saved for the report', async ({ page, who }, info) => {
	const { meeting, out } = info.project.metadata
	const saved = path.join(out, 'actas', `${meeting.slug}.odt`)
	// An Acta of an earlier run is never reported for this one.
	fs.rmSync(saved, { force: true })
	await login(page, who, '#escriba')
	await fill(page, meeting.title)
	await page.getByRole('textbox', { name: 'Asistentes', exact: true }).fill(meeting.asistentes.join('\n'))
	await begin(page)
	const id = shown(page)
	// Chromium plays the WAV once: the meeting is over once the page has recorded all of it.
	await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: (meeting.seconds + 60) * 1000 }).toBeGreaterThan(meeting.seconds)
	await end(page)
	await page.waitForURL(/#escriba$/)
	const { acta } = await settled(who, id, (one) => one.state === 'ready', ACTA_WAIT)
	const file = await download(who, `${DESTINATION}/Actas/${acta.name}`)
	expect(file.status, `the Acta ${acta.name}`).toBe(200)
	fs.mkdirSync(path.dirname(saved), { recursive: true })
	fs.writeFileSync(saved, file.body)
})
