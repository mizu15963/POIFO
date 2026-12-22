<form method="get" action="{{ route('admin.wiki.index') }}" class="card inline" role="search">
    <div style="flex:1"><input type="text" name="q" value="{{ $query ?? '' }}" maxlength="100" placeholder="仕様を検索（例: 有効期限、デジタルギフト）" aria-label="仕様を検索"></div>
    <button type="submit">検索</button>
</form>
