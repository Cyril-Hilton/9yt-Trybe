<?php
namespace App\Http\Controllers\Public;
use App\Http\Controllers\Controller;
use App\Models\OutreachProspect;
use Illuminate\Http\Request;
class OutreachOptOutController extends Controller
{
 public function show(OutreachProspect $prospect,Request $request)
 {
  return view('public.outreach-unsubscribe',['action'=>$request->fullUrl(),'done'=>(bool)$prospect->opted_out_at]);
 }
 public function update(OutreachProspect $prospect)
 {
  $prospect->update(['opted_out_at'=>now(),'status'=>'opted_out','next_follow_up_at'=>null]);
  return view('public.outreach-unsubscribe',['action'=>'','done'=>true]);
 }
}
