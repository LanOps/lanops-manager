<div class="table-responsive">
	<table class="table table-striped">
		<tbody>
			@foreach ($basket as $item)
				<tr>
					<td>
						<strong>@if ($item->event){{ $item->event->display_name }}: @endif{{ $item->name }}</strong>
					</td>
					<td class="text-end">
						x {{ $item->quantity }}
					</td>
					<td>
						@if ($item->price != null && $item->price != 0)
							{{ config('app.currency_symbol') }}{{ number_format($item->price, 2) }}
						@endif
					</td>
				</tr>
			@endforeach
			@if ($basket->referral_discount_total > 0)
				<tr>
					<td></td>
					<td class="text-end">
						<strong>Referral Discounts:</strong>
					</td>
					<td>
						-{{ config('app.currency_symbol') }}{{ number_format($basket->referral_discount_total, 2) }}
					</td>
				</tr>
			@endif
			@if (($basket->card_surcharge ?? 0) > 0)
				<tr>
					<td></td>
					<td class="text-end">
						<strong>Card Minimum Surcharge:</strong>
						<div><small class="text-body-secondary">Card payments must be at least {{ config('app.currency_symbol') }}{{ number_format(config('payments.minimum_charge'), 2) }}</small></div>
					</td>
					<td>
						{{ config('app.currency_symbol') }}{{ number_format($basket->card_surcharge, 2) }}
					</td>
				</tr>
			@endif
			@if ($basket->referral_code) 
			<tr>
				<td></td>
				<td class="text-end">
					<strong>Referral Code:</strong>
				</td>
				<td>
					{{ $basket->referral_code }}
				</td>
			</tr>
			@endif
			<tr>
				<td></td>
				<td class="text-end">
					<strong>Total:</strong>
				</td>
				<td>
					{{ config('app.currency_symbol') }}{{ number_format(max($basket->total, 0), 2) }}
				</td>
			</tr>
		</tbody>
	</table>
</div>