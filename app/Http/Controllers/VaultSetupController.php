<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

class VaultSetupController extends Controller
{
    /**
     * Show the vault setup page for LDAP users (new and migrating).
     * When the user has an existing privkey that can be decrypted with the migration
     * vault key, that key is passed so the client can re-encrypt the private key
     * without server involvement.
     *
     * If the existing privkey cannot be decrypted with the migration key (legacy format
     * left behind because the LDAP password changed, or a v2 key encrypted with an older
     * password), the client is asked to collect the user's previous password instead.
     */
    public function show(): View
    {
        $user = auth()->user();
        $vaultKeyHex = session('migration_vault_key_hex');

        $requiresPreviousPassword = ! is_null($user->privkey)
            && (! $user->isV2Format() || (! is_null($vaultKeyHex) && ! $user->vaultKeyDecryptsPrivkey($vaultKeyHex)));

        // For admin-created local users (raw password, no vault yet), vault setup should also
        // update the login credential so future logins use the vault password.
        $updateLoginHash = $user->auth_source !== 'ldap' && ! $user->uses_login_hash;

        return view('vault.setup', [
            'vaultKeyHex' => $requiresPreviousPassword ? null : $vaultKeyHex,
            'encryptedPrivkey' => $user->privkey,
            'vaultSalt' => $user->privkey_salt,
            'pubkey' => $user->pubkey,
            'updateLoginHash' => $updateLoginHash,
            'requiresPreviousPassword' => $requiresPreviousPassword,
        ]);
    }
}
