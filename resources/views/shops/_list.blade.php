<ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
    @foreach ($shops as $s)
        <li>
            <a href="{{ route('boutiques.edit', $s) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                <div class="min-w-0 flex-1">
                    <p @class(['truncate text-sm font-medium', 'text-slate-900' => $s->is_active, 'text-slate-500' => ! $s->is_active])>{{ $s->displayName() }}</p>
                    <p class="mt-0.5 truncate text-xs text-slate-500">
                        Reçus {{ $s->receipt_prefix }} · {{ $s->staff_count }} {{ $s->staff_count > 1 ? 'comptes actifs' : 'compte actif' }}
                        @if ($s->phone_1) · <span class="tabular">{{ \App\Support\Phone::format($s->phone_1) }}</span>@endif
                    </p>
                </div>
                <x-icon name="chevron-right" class="size-4 text-slate-400" />
            </a>
        </li>
    @endforeach
</ul>
