<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 // Hall labels are exact UTF-8 identifiers. VARBINARY avoids case/PAD SPACE collation merges; APIs retain the 100-character limit.
 public function up():void {Schema::create('floor_plans',function(Blueprint $t){$t->id();$t->foreignId('exhibition_id')->constrained('exhibitions')->restrictOnDelete();$t->binary('hall',400)->default('');$t->unsignedInteger('revision')->default(0);$t->unsignedInteger('width')->default(1000);$t->unsignedInteger('height')->default(600);$t->json('keepouts')->nullable();$t->string('background_path')->nullable();$t->string('background_mime',30)->nullable();$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->json('published_snapshot')->nullable();$t->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('published_at')->nullable();$t->timestamps();$t->unique(['exhibition_id','hall'],'floor_plan_scope');});}
 public function down():void {if(DB::table('floor_plans')->exists())throw new RuntimeException('Retain saved floor plans and private backgrounds; forward fix only');Schema::drop('floor_plans');}
};
