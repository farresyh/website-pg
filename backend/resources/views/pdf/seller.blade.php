{{-- ADR-152 decision 9: the issuing company, from PlatformSettings::sellerBlock(). --}}
<strong>{{ $seller['name'] ?? 'PekanGame' }}</strong><br>
@if($seller['reg_no']) Registration no. {{ $seller['reg_no'] }}<br> @endif
@if($seller['address']) {!! nl2br(e($seller['address'])) !!} @endif
