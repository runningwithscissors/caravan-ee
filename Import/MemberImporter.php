<?php

namespace BisonDigital\Caravan\Import;

/**
 * users.ndjson → EE members, per the plan's member strategy.
 *
 * match-or-assign (default): a user whose email matches a member (case-insensitive) maps
 * to that member; anyone else maps to the fallback member. Both are recorded with
 * created_by_caravan = 0, so undo never deletes them.
 *
 * match-or-create: unmatched users become members in the plan's role, with a random
 * password nobody knows (validated, hashed, then discarded) and no notification email.
 * Bundles exported with --no-pii have no emails and `user_{id}` logins: usernames then
 * come from the display name, and the email is a reserved `.invalid` placeholder.
 */
final class MemberImporter
{
    private Context $ctx;

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function import(array $user): void
    {
        $id = (string) $user['id'];
        $map = $this->ctx->map;
        $plan = $this->ctx->plan->get('members');

        $mapped = $map->eeId('user', $id);
        if ($mapped && ee('Model')->get('Member', $mapped)->count()) {
            $this->ctx->report->count('members', 'already mapped');

            return;
        }

        $email = trim((string) ($user['email'] ?? ''));
        if ($email !== '') {
            $match = ee('Model')->get('Member')->filter('email', $email)->first();
            if ($match) {
                $map->record('user', $id, 'member', (int) $match->member_id, false, ['matched' => 'email']);
                $this->ctx->report->count('members', 'matched by email');

                return;
            }
        }

        if (($plan['strategy'] ?? 'match-or-assign') !== 'match-or-create') {
            $fallback = (int) ($plan['fallback_member_id'] ?? 1);
            $map->record('user', $id, 'member', $fallback, false, ['assigned' => true]);
            $this->ctx->report->count('members', 'assigned to member #' . $fallback);
            $this->ctx->report->note('members', $email === '' ? 'users without an email (--no-pii) cannot be matched' : 'users with no matching member email', 1);

            return;
        }

        $this->create($user);
    }

    private function create(array $user): void
    {
        $id = (string) $user['id'];
        $username = $this->username($user);
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '' || ee('Model')->get('Member')->filter('email', $email)->count()) {
            $host = (string) parse_url($this->ctx->bundle->sourceSite(), PHP_URL_HOST);
            $email = 'wp-user-' . $id . '@' . ($host !== '' ? $host : 'wordpress') . '.invalid';
        }

        // A random password that satisfies EE's policy for validation, then only its hash
        // is stored. Nobody ever knows the plaintext, so the account cannot be logged into
        // until a password reset.
        $plain = bin2hex(random_bytes(16)) . 'Aa1!';
        $member = ee('Model')->make('Member', [
            'role_id'     => (int) ($this->ctx->plan->get('members')['role_id'] ?? 5),
            'username'    => $username,
            'screen_name' => mb_substr((string) ($user['display_name'] ?: $username), 0, 50),
            'email'       => $email,
            'password'    => $plain,
            'url'         => (string) ($user['url'] ?? ''),
            'join_date'   => ! empty($user['registered_gmt']) ? (int) strtotime($user['registered_gmt']) : ee()->localize->now,
            'language'    => ee()->config->item('deft_lang') ?: 'english',
        ]);
        $result = $member->validate();
        if (! $result->isValid()) {
            $errors = [];
            foreach ($result->getAllErrors() as $field => $rules) {
                $errors[] = $field . ': ' . strip_tags(implode(', ', (array) $rules));
            }
            throw new \RuntimeException("Cannot create a member for WordPress user {$id}: " . implode('; ', $errors));
        }
        if (! isset(ee()->auth)) {
            ee()->load->library('auth'); // not loaded under the CLI
        }
        $hashed = ee()->auth->hash_password($plain);
        $member->password = $hashed['password'];
        $member->salt = $hashed['salt'];
        unset($plain);
        $member->save();

        $this->ctx->map->record('user', $id, 'member', (int) $member->member_id, true, ['username' => $username]);
        $this->ctx->report->count('members', 'created');
    }

    private function username(array $user): string
    {
        $login = (string) ($user['login'] ?? '');
        $candidate = $login;
        if ($login === '' || preg_match('/^user_\d+$/', $login)) {
            $candidate = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($user['display_name'] ?? '')), '-'));
        }
        if (strlen($candidate) < 4) {
            $candidate = 'wp-user-' . $user['id'];
        }
        $candidate = substr($candidate, 0, 70);
        $base = $candidate;
        for ($i = 2; ee('Model')->get('Member')->filter('username', $candidate)->count(); $i++) {
            $candidate = $base . '-' . $i;
        }

        return $candidate;
    }
}
