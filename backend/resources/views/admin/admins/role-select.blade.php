<label for="role">権限</label>
<select id="role" name="role" @disabled($disabled ?? false)>
    @foreach (\App\Models\Admin::ROLE_LABELS as $value => $label)
        <option value="{{ $value }}" @selected($current === $value)>{{ $label }}{{ $value === \App\Models\Admin::ROLE_OWNER ? '（全部＋管理ユーザの追加・変更・削除）' : '（管理ユーザの画面以外）' }}</option>
    @endforeach
</select>
