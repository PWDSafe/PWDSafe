<template>
    <div
        class="mx-auto max-w-sm rounded-md border bg-white px-12 py-10 shadow-md dark:border-gray-700 dark:bg-gray-700"
    >
        <template v-if="!confirmingReset">
            <h3
                class="mb-2 text-xl font-semibold text-gray-700 dark:text-gray-200"
            >
                Set your safe password
            </h3>
            <p class="mb-6 text-sm text-gray-500 dark:text-gray-400">
                Your safe password encrypts your vault. It is never sent to the
                server.
            </p>

            <div
                v-if="statusMessage"
                class="mb-4 text-sm text-gray-600 italic dark:text-gray-300"
            >
                {{ statusMessage }}
            </div>

            <pwdsafe-alert v-if="errorMessage" theme="danger" classes="mb-4">
                {{ errorMessage }}
            </pwdsafe-alert>

            <form @submit.prevent="handleSubmit">
                <div v-if="requiresPreviousPassword" class="mb-6">
                    <label
                        class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                        for="previous_password"
                    >
                        Previous password
                    </label>
                    <pwdsafe-input
                        type="password"
                        id="previous_password"
                        v-model="previousPassword"
                        autocomplete="current-password"
                        required
                        autofocus
                    ></pwdsafe-input>
                    <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                        Your stored credentials are still protected by the
                        password you used before, e.g. your previous login
                        password. Enter it to keep access to them.
                    </p>
                </div>
                <div class="mb-3">
                    <label
                        class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                        for="safe_password"
                    >
                        Safe password
                    </label>
                    <pwdsafe-input
                        type="password"
                        id="safe_password"
                        v-model="safePassword"
                        autocomplete="new-password"
                        required
                        :autofocus="!requiresPreviousPassword"
                    ></pwdsafe-input>
                    <p
                        v-if="updateLoginHash"
                        class="mt-1 text-xs text-gray-400 dark:text-gray-500"
                    >
                        This will also be your new login password.
                    </p>
                </div>
                <div class="mb-6">
                    <label
                        class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                        for="safe_password_confirm"
                    >
                        Confirm
                    </label>
                    <pwdsafe-input
                        type="password"
                        id="safe_password_confirm"
                        v-model="safePasswordConfirm"
                        autocomplete="new-password"
                        required
                    ></pwdsafe-input>
                </div>
                <pwdsafe-button
                    type="submit"
                    class="w-full"
                    :disabled="submitting"
                >
                    {{ submitting ? 'Setting up…' : 'Set up safe' }}
                </pwdsafe-button>
            </form>

            <div v-if="requiresPreviousPassword" class="mt-4 text-center">
                <button
                    type="button"
                    class="text-sm text-gray-500 hover:underline dark:text-gray-400"
                    @click="confirmingReset = true"
                >
                    Don't remember your previous password?
                </button>
            </div>
        </template>

        <template v-else>
            <h3
                class="mb-2 text-xl font-semibold text-gray-700 dark:text-gray-200"
            >
                Start with an empty safe
            </h3>
            <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
                Without your previous password your stored credentials cannot be
                decrypted. Starting over permanently deletes all your stored
                credentials and group memberships.
            </p>

            <pwdsafe-alert theme="danger" classes="mb-4">
                This action cannot be undone.
            </pwdsafe-alert>

            <pwdsafe-alert v-if="resetError" theme="danger" classes="mb-4">
                {{ resetError }}
            </pwdsafe-alert>

            <div class="flex gap-3">
                <pwdsafe-button
                    theme="danger"
                    :disabled="resetting"
                    @click="handleReset"
                >
                    {{ resetting ? 'Resetting…' : 'Reset safe' }}
                </pwdsafe-button>
                <pwdsafe-button
                    theme="secondary"
                    :disabled="resetting"
                    @click="confirmingReset = false"
                >
                    Cancel
                </pwdsafe-button>
            </div>
        </template>
    </div>
</template>

<script>
import {
    deriveVaultKey,
    deriveLoginHash,
    decryptPrivkey,
    decryptPrivkeyWithPassword,
    encryptPrivkey,
    importVaultKey,
} from '../vault.js'
import forge from 'node-forge'

/**
 * Read the vault data the server rendered onto the mount element, plus the
 * vault key login.js may have stashed in sessionStorage.
 */
function readSetupData() {
    const appEl = document.getElementById('vault-setup-app')
    const pendingData = JSON.parse(
        sessionStorage.getItem('vault_pending') || '{}',
    )
    const requiresPreviousPassword = !!appEl?.dataset.requiresPreviousPassword

    return {
        csrfToken: appEl?.dataset.csrf,
        // When the server says the previous password is needed, any stashed key is known
        // not to decrypt the private key, so ignore it.
        existingVaultKeyHex: requiresPreviousPassword
            ? null
            : appEl?.dataset.vaultKeyHex || pendingData.vault_key_hex || null,
        existingEncryptedPrivkey: appEl?.dataset.encryptedPrivkey || null,
        existingVaultSalt: appEl?.dataset.vaultSalt || null,
        existingPubkey: appEl?.dataset.pubkey || null,
        updateLoginHash: !!appEl?.dataset.updateLoginHash,
        requiresPreviousPassword,
    }
}

export default {
    name: 'VaultSetup',

    data() {
        const setupData = readSetupData()
        return {
            safePassword: '',
            safePasswordConfirm: '',
            previousPassword: '',
            submitting: false,
            statusMessage: '',
            errorMessage: '',
            updateLoginHash: setupData.updateLoginHash,
            // An existing private key without a usable vault key can only be recovered with
            // the password it was encrypted with. Never silently replace it with new keys.
            requiresPreviousPassword:
                setupData.requiresPreviousPassword ||
                (!!setupData.existingEncryptedPrivkey &&
                    !setupData.existingVaultKeyHex),
            confirmingReset: false,
            resetting: false,
            resetError: '',
        }
    },

    methods: {
        async handleSubmit() {
            this.errorMessage = ''

            if (this.safePassword !== this.safePasswordConfirm) {
                this.errorMessage = 'Passwords do not match.'
                return
            }

            this.submitting = true

            try {
                const {
                    csrfToken,
                    existingVaultKeyHex,
                    existingEncryptedPrivkey,
                    existingVaultSalt,
                    existingPubkey,
                    updateLoginHash,
                } = readSetupData()

                let privkeyPem, pubkeyPem

                if (existingEncryptedPrivkey && this.requiresPreviousPassword) {
                    // Recovery: decrypt the existing private key with the password it was encrypted with.
                    this.statusMessage = 'Unlocking your existing safe…'
                    privkeyPem = await decryptPrivkeyWithPassword(
                        existingEncryptedPrivkey,
                        this.previousPassword,
                        existingVaultSalt,
                    )
                    pubkeyPem = existingPubkey
                } else if (existingEncryptedPrivkey) {
                    // Migration: re-encrypt the existing private key with the new vault key.
                    this.statusMessage = 'Re-encrypting your vault…'
                    try {
                        privkeyPem = await decryptPrivkey(
                            existingEncryptedPrivkey,
                            await importVaultKey(existingVaultKeyHex),
                        )
                    } catch {
                        this.requiresPreviousPassword = true
                        throw new Error(
                            'Your existing safe could not be unlocked automatically. Enter your previous password to keep access to your stored credentials.',
                        )
                    }
                    pubkeyPem = existingPubkey
                } else {
                    // New user: generate a fresh RSA-4096 key pair.
                    this.statusMessage = 'Generating keys…'
                    const keypair = await new Promise((resolve, reject) => {
                        forge.pki.rsa.generateKeyPair(
                            { bits: 4096, workers: -1 },
                            (err, kp) => {
                                if (err) reject(err)
                                else resolve(kp)
                            },
                        )
                    })
                    privkeyPem = forge.pki.privateKeyToPem(keypair.privateKey)
                    pubkeyPem = forge.pki.publicKeyToPem(keypair.publicKey)
                }

                this.statusMessage = 'Saving…'
                const newVaultSalt = Array.from(
                    crypto.getRandomValues(new Uint8Array(32)),
                )
                    .map((b) => b.toString(16).padStart(2, '0'))
                    .join('')
                const newVaultKey = await deriveVaultKey(
                    this.safePassword,
                    newVaultSalt,
                )
                const encryptedPrivkey = await encryptPrivkey(
                    privkeyPem,
                    newVaultKey,
                )

                const payload = {
                    encrypted_privkey: encryptedPrivkey,
                    vault_salt: newVaultSalt,
                    pubkey: pubkeyPem,
                }

                // For admin-created local accounts, the vault password replaces the temporary
                // admin password as the login credential.
                if (updateLoginHash) {
                    payload.login_hash = await deriveLoginHash(
                        newVaultKey,
                        this.safePassword,
                    )
                }

                const response = await fetch('/api/vault/setup', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify(payload),
                })

                const data = await response.json()
                if (!response.ok) {
                    throw new Error(data.message || 'Setup failed.')
                }

                sessionStorage.removeItem('vault_pending')
                // Store privkey in sessionStorage so the app works immediately.
                sessionStorage.setItem('vault_privkey', privkeyPem)
                window.location.href = data.redirect
            } catch (err) {
                this.errorMessage = err.message || 'An error occurred.'
                this.submitting = false
                this.statusMessage = ''
            }
        },

        async handleReset() {
            this.resetError = ''
            this.resetting = true

            try {
                const { csrfToken } = readSetupData()

                const response = await fetch('/api/vault/reset', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({}),
                })

                const data = await response.json()
                if (!response.ok) {
                    throw new Error(data.message || 'Reset failed.')
                }

                sessionStorage.removeItem('vault_pending')
                window.location.href = data.redirect
            } catch (err) {
                this.resetError = err.message || 'An error occurred.'
                this.resetting = false
            }
        },
    },
}
</script>
