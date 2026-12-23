@extends('layouts.admin')

@section('title', 'Create Article')

@section('content')
<div class="article-editor max-w-4xl mx-auto">
    <x-lunar-detail-heading>Create Article</x-lunar-detail-heading>

    <form action="{{ route('admin.articles.store') }}" method="POST" enctype="multipart/form-data" class="article-editor-form lunar-panel space-y-6">
        @csrf

        <div>
            <label for="article-title" class="block text-sm text-gray-300 mb-2">Title</label>
<input type="text" id="article-title" name="title" value="{{ old('title') }}" required
                   class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600 focus:ring-2 focus:ring-indigo-500">
            @error('title')<p class="text-sm text-red-400 mt-1">{{ $message }}</p>@enderror
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="article-type" class="block text-sm text-gray-300 mb-2">Type</label>
<select id="article-type" name="type" class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">
                    <option value="blog" {{ old('type', 'blog') === 'blog' ? 'selected' : '' }}>Blog</option>
                    <option value="news" {{ old('type', 'blog') === 'news' ? 'selected' : '' }}>News</option>
                </select>
            </div>
            <div>
                <label for="article-category" class="block text-sm text-gray-300 mb-2">Category</label>
<input type="text" id="article-category" name="category" value="{{ old('category') }}"
                       class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600"
                       placeholder="how-to, whats-on">
            </div>
        </div>

        <div>
            <label for="article-summary" class="block text-sm text-gray-300 mb-2">Summary</label>
<textarea id="article-summary" name="summary" rows="3" required
                      class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">{{ old('summary') }}</textarea>
            @error('summary')<p class="text-sm text-red-400 mt-1">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="article-content" class="block text-sm text-gray-300 mb-2">Content</label>
<textarea id="article-content" name="content" rows="10" required
                      class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">{{ old('content') }}</textarea>
            @error('content')<p class="text-sm text-red-400 mt-1">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="article-image" class="block text-sm text-gray-300 mb-2">Cover Image</label>
<input type="file" id="article-image" name="image" class="w-full text-gray-300">
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="article-meta_title" class="block text-sm text-gray-300 mb-2">Meta Title</label>
<input type="text" id="article-meta_title" name="meta_title" value="{{ old('meta_title') }}"
                       class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">
            </div>
            <div>
                <label for="article-meta_description" class="block text-sm text-gray-300 mb-2">Meta Description</label>
<textarea id="article-meta_description" name="meta_description" rows="2"
                          class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">{{ old('meta_description') }}</textarea>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="article-source_name" class="block text-sm text-gray-300 mb-2">Source Name</label>
<input type="text" id="article-source_name" name="source_name" value="{{ old('source_name', '9yt !Trybe') }}"
                       class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">
            </div>
            <div>
                <label for="article-source_url" class="block text-sm text-gray-300 mb-2">Source URL</label>
<input type="url" id="article-source_url" name="source_url" value="{{ old('source_url', url('/')) }}"
                       class="w-full px-4 py-3 bg-gray-700 text-white rounded-lg border border-gray-600">
            </div>
        </div>

        <div class="flex items-center gap-2">
            <input type="checkbox" name="is_published" id="is_published" class="h-4 w-4">
            <label for="is_published" class="text-sm text-gray-300">Publish now</label>
        </div>

        <div class="article-editor-actions flex flex-wrap gap-3">
            <a href="{{ route('admin.articles.index') }}" class="glass-btn-secondary glass-btn-md">Cancel</a>
            <button type="submit" class="glass-btn-primary glass-btn-md">Create</button>
        </div>
    </form>
</div>
@endsection
