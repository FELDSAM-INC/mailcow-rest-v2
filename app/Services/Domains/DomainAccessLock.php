<?php

namespace App\Services\Domains;

use App\Auth\Principal;
use App\Auth\Role;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recheck ownership inside a write transaction after locking the object being changed. Locking
 * reads see current assignments even under REPEATABLE READ and hold the authorizing rows until
 * commit, including an alias-domain mapping when it supplies access. Earlier path/bulk resolution
 * is not permission to mutate a subsequently transferred object.
 */
class DomainAccessLock
{
    public function primary(Principal $principal, string $domain, bool $requireExistingDomain = false): bool
    {
        if ($principal->role === Role::Admin) {
            return true;
        }

        if ($principal->role !== Role::DomainAdmin) {
            return false;
        }

        if ($requireExistingDomain && DB::table('domain')->where('domain', $domain)->sharedLock()->first(['domain']) === null) {
            return false;
        }

        return $this->assigned(DB::connection(), $principal, $domain);
    }

    /**
     * Mailbox rename and deletion commit SQL and talk to the mail store in separate steps.
     * Hold the assignment through the entire operation without changing those commit boundaries.
     */
    public function duringMailboxChange(Principal $principal, string $address, Closure $change): void
    {
        if ($principal->role === Role::Admin) {
            $change();

            return;
        }

        $db = DB::connection();
        $guard = $db->transactionLevel() > 0 ? $db : DB::connection(DB::getDefaultConnection().'::write');
        $guard->transaction(function () use ($guard, $principal, $address, $change): void {
            $domain = DB::table('mailbox')->where('username', $address)->where('kind', '')->value('domain');
            if ($principal->role !== Role::DomainAdmin || ! is_string($domain) || ! $this->assigned($guard, $principal, $domain)) {
                throw new NotFoundHttpException('The mailbox does not exist.');
            }

            $change();
        });
    }

    private function assigned(Connection $db, Principal $principal, string $domain): bool
    {
        return $db->table('domain_admins')->where('username', $principal->username)
            ->where('domain', $domain)->where('active', 1)->sharedLock()->first(['domain']) !== null;
    }

    public function includingAliases(Principal $principal, string $domain, bool $requireExistingDomain = false): bool
    {
        if ($this->primary($principal, $domain, $requireExistingDomain)) {
            return true;
        }

        if ($principal->role !== Role::DomainAdmin) {
            return false;
        }

        $alias = DB::table('alias_domain')->where('alias_domain', $domain)->sharedLock()->first(['target_domain']);

        return $alias !== null && $this->primary($principal, (string) $alias->target_domain, $requireExistingDomain);
    }
}
