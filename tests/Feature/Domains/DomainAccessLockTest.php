<?php

namespace Tests\Feature\Domains;

use App\Auth\AccountKind;
use App\Auth\AuthMethod;
use App\Auth\Principal;
use App\Auth\Role;
use App\Services\Domains\DomainAccessLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class DomainAccessLockTest extends TestCase
{
    public function test_mailbox_change_keeps_the_business_connection_free_and_requires_an_active_assignment(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.mailbox_change' => config('database.connections.'.$default)]);
        $business = DB::connection('mailbox_change');
        $principal = new Principal('guard-'.bin2hex(random_bytes(6)), Role::DomainAdmin, AccountKind::Admin, AuthMethod::Password);
        $address = 'box@guard.example';
        try {
            DB::setDefaultConnection('mailbox_change');
            $business->statement('CREATE TEMPORARY TABLE mailbox (username VARCHAR(255), domain VARCHAR(255), kind VARCHAR(10))');
            $business->table('mailbox')->insert(['username' => $address, 'domain' => 'guard.example', 'kind' => '']);
            $assignment = $business->table('domain_admins')->where('username', $principal->username);
            $assignment->insert(['username' => $principal->username, 'domain' => 'guard.example', 'active' => 1]);

            $scope = app(DomainAccessLock::class);
            $scope->duringMailboxChange($principal, $address, function () use ($business): void {
                $this->assertSame(0, $business->transactionLevel());
                $this->assertSame(1, DB::connection('mailbox_change::write')->transactionLevel());
            });
            $this->assertSame(0, DB::connection('mailbox_change::write')->transactionLevel());
            $assignment->update(['active' => 0]);
            $this->expectException(NotFoundHttpException::class);
            $scope->duringMailboxChange($principal, $address, fn () => $this->fail('An inactive assignment must not authorize any mailbox work.'));
        } finally {
            $business->table('domain_admins')->where('username', $principal->username)->delete();
            DB::setDefaultConnection($default);
            DB::purge('mailbox_change::write');
            DB::purge('mailbox_change');
        }
    }

    public function test_current_reads_and_locks_cover_grant_revocation_and_alias_transfers(): void
    {
        $default = DB::getDefaultConnection();
        config([
            'database.connections.scope_writer' => config('database.connections.'.$default),
            'database.connections.scope_observer' => config('database.connections.'.$default),
        ]);
        $writer = DB::connection('scope_writer');
        $observer = DB::connection('scope_observer');
        $name = 'scope-lock-'.bin2hex(random_bytes(4));
        $domain = $name.'.example';
        $alias = 'alias.'.$domain;
        $principal = new Principal($name, Role::DomainAdmin, AccountKind::Admin, AuthMethod::Password);
        $scope = app(DomainAccessLock::class);

        try {
            $observer->table('domain_admins')->insert(['username' => $name, 'domain' => $domain, 'active' => 1]);
            $observer->table('alias_domain')->insert(['alias_domain' => $alias, 'target_domain' => $domain, 'active' => 1]);
            $writer->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $observer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('scope_writer');

            $writer->beginTransaction();
            $this->assertSame(1, (int) $writer->table('domain_admins')->where('username', $name)->value('active'));
            $observer->table('domain_admins')->where('username', $name)->update(['active' => 0]);
            $this->assertFalse($scope->primary($principal, $domain), 'Authorization must not reuse the earlier snapshot.');
            $writer->commit();

            $observer->table('domain_admins')->where('username', $name)->update(['active' => 1]);
            $writer->beginTransaction();
            $this->assertTrue($scope->includingAliases($principal, $alias));
            foreach (['domain_admins', 'alias_domain'] as $table) {
                try {
                    $observer->table($table)->where($table === 'domain_admins' ? 'username' : 'alias_domain', $table === 'domain_admins' ? $name : $alias)
                        ->update($table === 'domain_admins' ? ['active' => 0] : ['target_domain' => 'foreign.example']);
                    $this->fail('Ownership must remain locked until the mutation commits.');
                } catch (QueryException $e) {
                    $this->assertSame(1205, $e->errorInfo[1]);
                }
            }
            $writer->commit();
            $this->assertSame(1, $observer->table('domain_admins')->where('username', $name)->update(['active' => 0]));
            $this->assertSame(1, $observer->table('alias_domain')->where('alias_domain', $alias)->update(['target_domain' => 'foreign.example']));
        } finally {
            while ($writer->transactionLevel() > 0) {
                $writer->rollBack();
            }
            DB::setDefaultConnection($default);
            $observer->table('alias_domain')->where('alias_domain', $alias)->delete();
            $observer->table('domain_admins')->where('username', $name)->delete();
            DB::purge('scope_writer');
            DB::purge('scope_observer');
        }
    }
}
