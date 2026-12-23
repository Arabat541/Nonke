<x-layouts.app :title="$report->title()">
    <x-page-header :title="$report->title()" :subtitle="$report->description()" :back="route('rapports.index')" />
    @include('reports._filters')
    <div class="space-y-8">
        @foreach ($sections as $n => $section)
            <x-reports.section :$section :page="'p'.($n + 1)" />
        @endforeach
    </div>
</x-layouts.app>
