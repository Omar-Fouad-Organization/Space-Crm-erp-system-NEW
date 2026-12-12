<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
class DatabaseSeeder extends Seeder {
    public function run(): void {
        if (!DB::table('users')->exists()) {
            $email=trim((string) env('CRM_ADMIN_EMAIL'));
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>255) {
                throw new \RuntimeException('Set CRM_ADMIN_EMAIL to the administrator’s email address before seeding.');
            }
            $password=env('CRM_ADMIN_PASSWORD');
            if (!$password || strlen($password)<12) throw new \RuntimeException('Set CRM_ADMIN_PASSWORD (at least 12 characters) before seeding.');
            DB::table('users')->insert(['name'=>'SPACE Administrator','email'=>$email,'password'=>Hash::make($password),'role'=>'super_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        }
        DB::table('settings')->insertOrIgnore(['id'=>1,'company_name'=>'SPACE Organizing','currency'=>'EGP','created_at'=>now(),'updated_at'=>now()]);
    }
}
