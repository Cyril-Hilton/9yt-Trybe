@extends('layouts.admin')

@section('title', 'Articles')

@section('content')
<div class="article-manager">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-5 mb-6">
        <div>
            <x-lunar-detail-heading>Articles</x-lunar-detail-heading>
            <p class="text-gray-400">Manage blog and news content</p>
        </div>
        <a href="{{ route('admin.articles.create') }}" class="glass-btn-primary glass-btn-md self-start">
            New Article
        </a>
    </div>

    <div class="lunar-panel bg-gray-800 rounded-xl overflow-x-auto border border-gray-700">
        <table class="article-table min-w-full divide-y divide-gray-700">
            <thead class="bg-gray-900">
                <tr>
                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-400 uppercase tracking-wider">Title</th>
                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-400 uppercase tracking-wider">Type</th>
                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-400 uppercase tracking-wider">Category</th>
                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-400 uppercase tracking-wider">Status</th>
                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-400 uppercase tracking-wider">Published</th>
                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-400 uppercase tracking-wider">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-700">
                @forelse($articles as $article)
                <tr class="hover:bg-gray-750 transition">
                    <td data-label="Title" class="px-6 py-4 text-sm text-white">
                        <div class="font-semibold">{{ $article->title }}</div>
                        <div class="text-xs text-gray-400">{{ Str::limit($article->description, 80) }}</div>
                    </td>
                    <td data-label="Type" class="px-6 py-4 text-sm text-gray-300">
                        {{ $article->type ?? 'news' }}
                    </td>
                    <td data-label="Category" class="px-6 py-4 text-sm text-gray-300">
                        {{ $article->category ?? '-' }}
                    </td>
                    <td data-label="Status" class="px-6 py-4 text-sm">
                        <span class="px-2 py-1 rounded-full text-xs font-semibold {{ $article->is_published ? 'bg-green-900 text-green-200' : 'bg-yellow-900 text-yellow-200' }}">
                            {{ $article->is_published ? 'Published' : 'Draft' }}
                        </span>
                    </td>
                    <td data-label="Published" class="px-6 py-4 text-sm text-gray-400">
                        {{ $article->published_at ? $article->published_at->format('M d, Y') : '-' }}
                    </td>
                    <td data-label="Actions" class="px-6 py-4 text-right text-sm">
                        <a href="{{ route('admin.articles.edit', $article) }}" class="text-indigo-400 hover:text-indigo-300 mr-3">Edit</a>
                        <form action="{{ route('admin.articles.destroy', $article) }}" method="POST" class="inline" onsubmit="return !!window.TrybeUI && TrybeUI.confirmForm(this,event,'Delete this article?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-red-400 hover:text-red-300">Delete</button>
                        </form>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="px-6 py-8 text-center text-gray-400">No articles yet.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-6">
        {{ $articles->links() }}
    </div>
</div>
@endsection
