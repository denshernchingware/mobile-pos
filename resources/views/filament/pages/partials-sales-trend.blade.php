<x-filament::section heading="Sales trend">
    <div class="pos-trend-controls" aria-label="Sales trend grouping">
        @foreach (\App\Reports\SalesTrend::GROUPS as $group => $label)
            <x-filament::button tag="a" :color="$trendGroup === $group ? 'primary' : 'gray'" :aria-pressed="$trendGroup === $group ? 'true' : 'false'"
                :href="\App\Filament\Pages\Dashboard::getUrl(['from'=>$from,'to'=>$to,'trendGroup'=>$group])">{{ $label }}</x-filament::button>
        @endforeach
    </div>
    @if ($trend === null)
        <p>Choose up to 366 calendar days to draw this chart.</p>
    @else
        <p>{{ $owner ? 'Net recorded sales' : 'My recorded sales before owner corrections' }} (bars) and three-period moving average (line), both in {{ $currency }} minor units.</p>
        <p class="pos-trend-note">The average starts in period three. Empty periods are zero. @if ($trendGroup==='weekly') Weeks start on Monday. @endif Only dates inside the selected range are counted.</p>
        <div class="pos-trend-scroll" tabindex="0" aria-label="Scrollable sales trend chart">
            <svg data-chart="sales-trend" viewBox="0 0 {{ $trend['width'] }} 222" style="width:100%;min-width:{{ $trend['width'] }}px;display:block" role="img"
                aria-label="Sales trend bars and three-period moving average">
                @foreach ($trend['ticks'] as $tick)
                    <line x1="75" x2="{{ $trend['width']-14 }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" stroke="#94a3b8" stroke-opacity=".40"/>
                    <text x="68" y="{{ $tick['y']+4 }}" text-anchor="end" class="pos-trend-axis">{{ $tick['label'] }}</text>
                @endforeach
                <line x1="75" x2="{{ $trend['width']-14 }}" y1="{{ $trend['zero'] }}" y2="{{ $trend['zero'] }}" stroke="#64748b"/>
                @foreach ($trend['marks'] as $i => $bar)
                    <rect x="{{ $bar['x'] - $trend['barWidth']/2 }}" y="{{ $bar['y'] }}" width="{{ $trend['barWidth'] }}"
                        height="{{ max(1,$bar['height']) }}" fill="{{ $bar['negative'] ? '#be123c' : '#2563eb' }}">
                        <title>{{ $trend['points'][$i]['date'] }}: {{ $trend['points'][$i]['amount'] }} {{ $currency }} minor units</title>
                    </rect>
                    @if ($bar['label'])
                        <text x="{{ $bar['x'] }}" y="211" text-anchor="middle" class="pos-trend-axis">{{ $trend['group']==='weekly' ? substr($trend['points'][$i]['label'],8) : $trend['points'][$i]['label'] }}</text>
                    @endif
                @endforeach
                @if (count($trend['line']) > 1)
                    <polyline points="{{ collect($trend['line'])->map(fn ($p)=>$p['x'].','.$p['y'])->implode(' ') }}" fill="none" stroke="#c2410c" stroke-width="2.5"/>
                @endif
                @foreach ($trend['line'] as $point)
                    <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="3" fill="#c2410c">
                        <title>{{ $trend['points'][$point['index']]['date'] }}: three-period average {{ $trend['points'][$point['index']]['average'] }}</title>
                    </circle>
                @endforeach
            </svg>
        </div>
    @endif
</x-filament::section>
