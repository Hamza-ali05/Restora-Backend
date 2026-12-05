<div class="card">
    @if (!empty($card['logo_data_uri']))
        <img class="logo" src="{{ $card['logo_data_uri'] }}" alt="">
    @endif
    <p class="brand">{{ $card['restaurant_name'] }}</p>
    <p class="floor">{{ $card['floor_name'] }}</p>
    <p class="label">{{ $card['label'] }}</p>
    <p class="capacity">Seats {{ $card['capacity'] }}</p>
    <div class="qr">
        <img src="{{ $card['qr_data_uri'] }}" alt="QR code for {{ $card['label'] }}">
    </div>
    <p class="hint">Scan to view the menu and order</p>
</div>
