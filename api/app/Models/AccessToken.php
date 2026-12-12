<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sanctum stamps "last used" on the token with every request, which is one
 * database write per page request for every member. Once a few minutes is
 * plenty for knowing when a session was last active.
 */
class AccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    public function save(array $options = [])
    {
        $changed = array_keys($this->getDirty());
        if ($this->exists && $changed === ['last_used_at']) {
            $before = $this->getOriginal('last_used_at');
            if ($before !== null && now()->diffInSeconds($before, true) < 300) {
                return true;
            }
        }

        return parent::save($options);
    }
}
