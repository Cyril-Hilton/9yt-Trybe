<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
class SpotlightController extends Controller {
 private function authorizeAdmin(): void {abort_unless(auth('admin')->user()?->isSuperAdmin(),403);}
 public function index(){ $this->authorizeAdmin();$slot=(int)request()->query('slot',1);abort_unless(in_array($slot,[1,2,3],true),404);$key=$slot===1?'trybe_spotlight':'trybe_spotlight_'.$slot;return view('admin.spotlight.index',['spotlight'=>PlatformSetting::get($key,[]),'slot'=>$slot,'slots'=>array_map(fn($n)=>PlatformSetting::get($n===1?'trybe_spotlight':'trybe_spotlight_'.$n,[]),[1,2,3])]); }
 public function update(Request $request){
  $this->authorizeAdmin();$data=$request->validate(['slot'=>'nullable|integer|between:1,3','title'=>'required|string|max:100','caption'=>'nullable|string|max:500','link'=>'nullable|url:http,https|max:1000','enabled'=>'nullable|boolean','media'=>'nullable|file|mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/webm|max:122880','poster'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120']);
  $slot=(int)($data['slot']??1);$key=$slot===1?'trybe_spotlight':'trybe_spotlight_'.$slot;$current=PlatformSetting::get($key,[]);$next=['title'=>$data['title'],'caption'=>$data['caption']??'','link'=>$data['link']??null,'enabled'=>$request->boolean('enabled')];$new=[];
  try{if($request->hasFile('media')){$file=$request->file('media');$image=str_starts_with($file->getMimeType(),'image/');$next['kind']=$image?'image':'video';if($image){$next['path']=$this->image($file);$new[]=$next['path'];$next['poster']=null;}else{$next['path']=$file->store('spotlight','public');$new[]=$next['path'];$next['poster']=$request->hasFile('poster')?$this->image($request->file('poster')):null;if($next['poster'])$new[]=$next['poster'];}}else{$next+=array_intersect_key($current,array_flip(['path','poster','kind','mobile_path']));}if($next['enabled']&&empty($next['path']))throw \Illuminate\Validation\ValidationException::withMessages(['media'=>'Upload an image or video before showing Spotlight.']);PlatformSetting::set($key,json_encode($next,JSON_THROW_ON_ERROR),'json','content');\Illuminate\Support\Facades\Cache::forever('public:spotlight:revision',microtime(true));}catch(\Throwable $e){foreach($new as $path)Storage::disk('public')->delete($path);throw $e;}
  // Prior assets are retained for rollback; the live slot changes only after a successful save.
  return back()->with('success','Trybe Spotlight updated.');
 }
 private function image($file):string {$size=getimagesize($file->getRealPath());if(!$size||$size[0]*$size[1]>40000000)throw \Illuminate\Validation\ValidationException::withMessages(['media'=>'Please optimize this very large image in the upload form first.']);$src=imagecreatefromstring(file_get_contents($file->getRealPath()));if(!$src)throw \Illuminate\Validation\ValidationException::withMessages(['media'=>'This image could not be read.']);$scale=min(1,1920/max($size[0],$size[1]));$dst=imagecreatetruecolor(max(1,(int)($size[0]*$scale)),max(1,(int)($size[1]*$scale)));imagealphablending($dst,false);imagesavealpha($dst,true);imagecopyresampled($dst,$src,0,0,0,0,imagesx($dst),imagesy($dst),$size[0],$size[1]);ob_start();imagewebp($dst,null,85);$bytes=ob_get_clean();imagedestroy($src);imagedestroy($dst);$path='spotlight/'.\Illuminate\Support\Str::uuid().'.webp';Storage::disk('public')->put($path,$bytes);return $path;}
}
