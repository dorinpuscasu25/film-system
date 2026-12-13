<section class="cms-pricing">
    <h2>{{ $labels['title'] }}</h2>
    @if($plans->isEmpty())
        <p>{{ $labels['empty'] }}</p>
    @else
        <div class="cms-table-scroll" role="region" aria-label="{{ $labels['title'] }}" tabindex="0">
            <table>
                <caption>{{ $labels['title'] }}</caption>
                <thead>
                    <tr>
                        @foreach(['plan', 'quality', 'access', 'duration', 'price'] as $column)
                            <th scope="col">{{ $labels[$column] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($plans as $plan)
                        @foreach($plan->items ?? [] as $item)
                            <tr>
                                <th scope="row">{{ $plan->publicName() }}</th>
                                <td>{{ $item['quality'] }}</td>
                                <td>{{ $labels[$item['offer_type']] }}</td>
                                <td>
                                    @if($item['offer_type'] === 'lifetime')
                                        {{ $labels['lifetime'] }}
                                    @elseif(!empty($item['rental_hours']))
                                        {{ $item['rental_hours'] }} {{ $labels['hours'] }}
                                    @else
                                        {{ $item['rental_days'] }} {{ $labels['days'] }}
                                    @endif
                                </td>
                                <td class="cms-price">{{ number_format((float) $item['price_amount'], 2, '.', ' ') }} {{ $plan->currency }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="cms-muted">{{ $labels['note'] }}</p>
    @endif
</section>
