@extends('layouts.admin')
@section('title','Trybe Spotlight')
@section('content')
<div class="max-w-3xl mx-auto p-5"><h1 class="text-3xl mb-3">Trybe Spotlight</h1><nav class="flex flex-wrap gap-3 my-5" aria-label="Spotlight slots">@foreach([1,2,3] as $n)<a class="glass-btn-secondary" href="{{ route('admin.spotlight.index',['slot'=>$n]) }}" @if($slot===$n)aria-current="page"@endif>Spotlight {{ $n }} · {{ empty($slots[$n-1]['path'])?'Empty':'Replace / edit' }}</a>@endforeach</nav><p>You can publish up to three Spotlights. To add a fourth, replace one of these slots.</p><p class="mb-6">Show your event artwork or a film of what the Trybe can do. Portrait and landscape are welcome.</p><form id="spotlight-upload" method="post" action="{{ route('admin.spotlight.update') }}" enctype="multipart/form-data" class="glass p-6 space-y-5">@csrf<input type="hidden" name="slot" value="{{ $slot }}">
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if(session('success'))<p role="status">{{ session('success') }}</p>@endif
<label class="block">Title<input class="w-full" name="title" required maxlength="100" value="{{ old('title',$spotlight['title']??'Trybe Spotlight') }}"></label>
<label class="block">Caption<textarea class="w-full" name="caption" maxlength="500">{{ old('caption',$spotlight['caption']??'') }}</textarea></label>
<label class="block">Optional destination<input class="w-full" name="link" type="url" value="{{ old('link',$spotlight['link']??'') }}"></label>
<label class="block">Image or video<input class="w-full" id="spotlight-file" name="media" type="file" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime,.mov"></label><p>Images are resized for sharp display. Large videos are optimized before upload; keep this tab open during processing. Maximum uploaded video: 120 MB. Short highlight films give the best experience.</p>
<label class="block">Optional video cover image<input class="w-full" name="poster" type="file" accept="image/jpeg,image/png,image/webp"></label>
<label><input name="enabled" type="checkbox" value="1" @checked(old('enabled',$spotlight['enabled']??false))> Show on homepage</label>
<p id="spotlight-progress" role="status" aria-live="polite"></p><button class="glass-btn-primary" type="submit">Save Spotlight</button></form>
@if(!empty($spotlight['path']))<div class="glass p-5 mt-6">@if(($spotlight['kind']??'')==='video')<video controls preload="none" style="max-width:100%;max-height:500px" src="{{ Storage::disk('public')->url($spotlight['path']) }}"></video>@else<img style="max-width:100%;max-height:500px;object-fit:contain" src="{{ Storage::disk('public')->url($spotlight['path']) }}" alt="{{ $spotlight['title'] }}">@endif</div>@endif</div>
<script src="{{ asset('js/spotlight-upload.js') }}?v={{ filemtime(public_path('js/spotlight-upload.js')) }}" defer></script>
@endsection
