/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { login } from '@nextcloud/e2e-test-server/playwright'
import { request } from '@playwright/test'
import { createGuest, expect, NEXTCLOUD_URL, test, uniqueSuffix } from '../support/fixtures.ts'

const endpoints = {
	sharees: '/ocs/v2.php/apps/files_sharing/api/v1/sharees?itemType=file&shareType[]=0&lookup=false&format=json',
	autocomplete: '/ocs/v2.php/core/autocomplete/get?shareTypes[]=0&format=json',
}

for (const auth of ['session', 'basic auth']) {
	test(`Guests only find guests of their own groups using ${auth}`, async ({ adminApi, createdUsers }) => {
		const suffix = uniqueSuffix()
		const password = `Playwright-${uniqueSuffix()}-${suffix}`
		const createTestGuest = async (name: string) => {
			const guest = { displayName: `${name} ${suffix}`, email: `${name}-${suffix}@example.com` }
			const uid = await createGuest(adminApi, guest)
			createdUsers.push(uid)
			return { ...guest, uid }
		}
		const searching = await createTestGuest('searching')
		const other = await createTestGuest('other')
		const member = await createTestGuest('member')

		const group = `group-${suffix}`
		expect((await adminApi.post('/ocs/v2.php/cloud/groups', { form: { groupid: group } })).ok()).toBeTruthy()
		for (const { uid } of [searching, member]) {
			const response = await adminApi.post(`/ocs/v2.php/cloud/users/${encodeURIComponent(uid)}/groups`, { form: { groupid: group } })
			expect(response.ok()).toBeTruthy()
		}
		const passwordResponse = await adminApi.put(`/ocs/v2.php/cloud/users/${encodeURIComponent(searching.uid)}`, {
			form: { key: 'password', value: password },
		})
		expect(passwordResponse.ok()).toBeTruthy()

		const basicAuth = 'Basic ' + Buffer.from(`${searching.uid}:${password}`).toString('base64')
		const newGuestApi = () => request.newContext({
			baseURL: `${NEXTCLOUD_URL}/index.php/`,
			extraHTTPHeaders: {
				'OCS-APIRequest': 'true',
				...(auth === 'basic auth' ? { Authorization: basicAuth } : {}),
			},
		})
		let guestApi = await newGuestApi()
		if (auth === 'session') {
			await login(guestApi, { userId: searching.uid, password, language: 'en' })
		}
		const getAsGuest = async (url: string) => {
			if (auth === 'basic auth') {
				// Drop the session cookie, it would replace basic auth after the first request
				await guestApi.dispose()
				guestApi = await newGuestApi()
			}
			const response = await guestApi.get(url)
			expect(response.status()).toBe(200)
			return await response.text()
		}

		for (const [endpoint, url] of Object.entries(endpoints)) {
			for (const search of [suffix, other.displayName, other.email, '']) {
				const query = `${url}&search=${encodeURIComponent(search)}`
				// The other guest is there to be found
				expect(await (await adminApi.get(query)).text(), `admin, ${endpoint}: "${search}"`).toContain(other.uid)
				expect.soft(await getAsGuest(query), `guest, ${endpoint}: "${search}"`).not.toContain(other.uid)
			}
			expect.soft(await getAsGuest(`${url}&search=${suffix}`), `guest, ${endpoint}: member of the same group`).toContain(member.uid)
		}

		await guestApi.dispose()
		await adminApi.delete(`/ocs/v2.php/cloud/groups/${group}`)
	})
}
