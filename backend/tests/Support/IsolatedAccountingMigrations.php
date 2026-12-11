<?php
namespace Tests\Support;
use Illuminate\Foundation\Testing\{DatabaseMigrations,RefreshDatabaseState};
use Illuminate\Support\Facades\DB;
/** Real committed concurrency tests need one fresh isolated schema, not teardown rebuild + rollback. */
trait IsolatedAccountingMigrations {
 use DatabaseMigrations;
 public function runDatabaseMigrations() {
  if(!app()->environment('testing')||config('database.default')!=='mysql'||config('database.connections.mysql.database')!=='space_crm_test'||!in_array(config('database.connections.mysql.host'),['127.0.0.1','localhost'],true)||!empty(config('database.connections.mysql.url'))||DB::selectOne('SELECT DATABASE() AS n')->n!=='space_crm_test')throw new \RuntimeException('Refusing concurrency refresh outside the dedicated synthetic database');
  CommittedTestSchema::identity();
  if(!CommittedTestSchema::knownCleanSchema()){
   $this->beforeRefreshingDatabase();$this->refreshTestDatabase();$this->afterRefreshingDatabase();CommittedTestSchema::capture();
  }
  // Truncate synthetic rows only, retaining and verifying actual SQL guards.
  // Schema-changing cases force a fresh rebuild instead of reusing altered DDL.
  $this->beforeApplicationDestroyed(function(){CommittedTestSchema::cleanup();});
 }
}
