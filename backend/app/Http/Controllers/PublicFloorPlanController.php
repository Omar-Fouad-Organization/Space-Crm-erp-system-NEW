<?php
namespace App\Http\Controllers;
use App\Services\FloorPlans;
use Illuminate\Http\Request;
class PublicFloorPlanController extends Controller {
 public function index(FloorPlans $plans){return response()->json(['data'=>$plans->publicPlans()])->header('Cache-Control','no-store');}
 public function background(int $plan,Request $request,FloorPlans $plans){return $plans->publicBackground($plan,(int)$request->query('revision'));}
}
