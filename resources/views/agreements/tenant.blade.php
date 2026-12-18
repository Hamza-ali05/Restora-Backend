<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Restora Service Agreement — {{ $tenant->name }}</title>
  <style>
    @page {
      margin: 0;
      size: A4;
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      padding: 0;
      font-family: DejaVu Sans, sans-serif;
      color: #2c2419;
      font-size: 10.5pt;
      line-height: 1.45;
      background: #fff;
    }

    .page {
      width: 210mm;
      min-height: 297mm;
      padding: 18mm 18mm 16mm;
      position: relative;
      page-break-after: always;
      background: #fff;
    }

    .page:last-child {
      page-break-after: auto;
    }

    .band {
      height: 8px;
      background: #98774d;
      margin: -18mm -18mm 14mm;
    }

    .band-bottom {
      position: absolute;
      left: 0;
      right: 0;
      bottom: 0;
      height: 6px;
      background: #527b5c;
    }

    .header {
      width: 100%;
      margin-bottom: 14px;
      padding-bottom: 8px;
      border-bottom: 1px solid #e4d8c5;
    }

    .header-table {
      width: 100%;
      border-collapse: collapse;
    }

    .header-table td {
      vertical-align: middle;
      padding: 0;
    }

    .logo-wrap {
      width: 50%;
      height: 48px;
      text-align: left;
    }

    .logo-wrap.right {
      text-align: right;
    }

    .logo-wrap img {
      height: 48px;
      max-width: 144px;
    }

    .logo-fallback {
      display: inline-block;
      padding: 10px 14px;
      border: 1.5px solid #98774d;
      color: #98774d;
      font-size: 11pt;
      font-weight: bold;
      letter-spacing: 0.04em;
      text-transform: uppercase;
    }

    .header-center {
      text-align: center;
      padding: 10px 10px 0;
    }

    .doc-kicker {
      font-size: 8pt;
      letter-spacing: 0.22em;
      text-transform: uppercase;
      color: #527b5c;
      margin: 0 0 4px;
      font-weight: bold;
    }

    .doc-title {
      margin: 0;
      font-size: 16pt;
      color: #2c2419;
      letter-spacing: 0.02em;
      font-weight: bold;
    }

    .meta-row {
      width: 100%;
      border-collapse: collapse;
      margin: 12px 0 16px;
      background: #f7f2ea;
      border: 1px solid #e4d8c5;
    }

    .meta-row td {
      padding: 8px 12px;
      font-size: 8.5pt;
      width: 25%;
      vertical-align: top;
    }

    .meta-label {
      display: block;
      color: #8e7558;
      text-transform: uppercase;
      letter-spacing: 0.08em;
      font-size: 7.5pt;
      margin-bottom: 2px;
    }

    .meta-value {
      font-weight: bold;
      color: #2c2419;
    }

    h2.section {
      margin: 16px 0 8px;
      font-size: 11pt;
      color: #98774d;
      border-bottom: 1.5px solid #e4d8c5;
      padding-bottom: 4px;
      letter-spacing: 0.04em;
      text-transform: uppercase;
    }

    p {
      margin: 0 0 8px;
      text-align: justify;
    }

    .parties {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 6px;
    }

    .parties td {
      width: 50%;
      vertical-align: top;
      padding: 10px 12px;
      border: 1px solid #e4d8c5;
      background: #fcfaf7;
    }

    .party-label {
      font-size: 7.5pt;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      color: #527b5c;
      font-weight: bold;
      margin-bottom: 4px;
    }

    .party-name {
      font-size: 12pt;
      font-weight: bold;
      margin-bottom: 4px;
    }

    .party-detail {
      font-size: 8.5pt;
      color: #5a4d3d;
      margin: 0 0 2px;
    }

    ul.clauses {
      margin: 0 0 8px;
      padding-left: 16px;
    }

    ul.clauses li {
      margin-bottom: 6px;
      text-align: justify;
    }

    .highlight {
      background: #f3eee5;
      border-left: 3px solid #98774d;
      padding: 10px 12px;
      margin: 10px 0;
    }

    .highlight strong {
      color: #98774d;
    }

    .plan-box {
      border: 1.5px solid #98774d;
      padding: 12px 14px;
      margin: 8px 0 12px;
      background: #fbf8f3;
    }

    .plan-title {
      font-size: 12pt;
      font-weight: bold;
      color: #2c2419;
      margin: 0 0 6px;
    }

    .plan-grid {
      width: 100%;
      border-collapse: collapse;
    }

    .plan-grid td {
      padding: 4px 0;
      font-size: 9.5pt;
      width: 50%;
      vertical-align: top;
    }

    .plan-grid .lbl {
      color: #8e7558;
    }

    .features {
      margin: 6px 0 0;
      padding-left: 16px;
    }

    .features li {
      margin-bottom: 3px;
      font-size: 9pt;
    }

    .footer-note {
      position: absolute;
      left: 18mm;
      right: 18mm;
      bottom: 12mm;
      font-size: 7.5pt;
      color: #8e7558;
      border-top: 1px solid #e4d8c5;
      padding-top: 6px;
    }

    .footer-table {
      width: 100%;
      border-collapse: collapse;
    }

    .footer-table td {
      width: 40%;
      vertical-align: bottom;
      color: #5a4d3d;
      line-height: 1.4;
    }

    .footer-table td strong {
      color: #2c2419;
    }

    .footer-table td.right {
      text-align: right;
    }

    .footer-table td.page-no {
      width: 20%;
      text-align: center;
      color: #98774d;
      font-weight: bold;
    }

    .warn {
      background: #f8f1e8;
      border: 1px solid #d4b896;
      padding: 12px 14px;
      margin: 10px 0 14px;
    }

    .warn-title {
      font-weight: bold;
      color: #8a5a2b;
      margin: 0 0 6px;
      font-size: 10.5pt;
      text-transform: uppercase;
      letter-spacing: 0.06em;
    }

    .signatures {
      width: 100%;
      border-collapse: collapse;
      margin-top: 28px;
    }

    .signatures td {
      width: 50%;
      vertical-align: top;
      padding: 0 10px;
    }

    .sig-card {
      border: 1.5px solid #cbb89a;
      padding: 14px 14px 18px;
      min-height: 170px;
      background: #fff;
    }

    .sig-role {
      font-size: 7.5pt;
      letter-spacing: 0.14em;
      text-transform: uppercase;
      color: #527b5c;
      font-weight: bold;
      margin-bottom: 6px;
    }

    .sig-entity {
      font-size: 11pt;
      font-weight: bold;
      margin-bottom: 18px;
    }

    .sig-line {
      border-bottom: 1px solid #2c2419;
      height: 42px;
      margin: 8px 0 6px;
    }

    .sig-caption {
      font-size: 8pt;
      color: #5a4d3d;
      margin: 0 0 10px;
    }

    .sig-meta {
      font-size: 8pt;
      color: #8e7558;
      margin-top: 8px;
    }

    .closing {
      margin-top: 10px;
      font-size: 9.5pt;
      font-style: italic;
      color: #5a4d3d;
    }
  </style>
</head>
<body>
  {{-- PAGE 1 --}}
  <div class="page">
    <div class="band"></div>

    <div class="header">
      <table class="header-table">
        <tr>
          <td class="logo-wrap">
            @if ($restoraLogoSrc)
              <img src="{{ $restoraLogoSrc }}" alt="Restora">
            @else
              <span class="logo-fallback">Restora</span>
            @endif
          </td>
          <td class="logo-wrap right">
            @if ($restaurantLogoSrc)
              <img src="{{ $restaurantLogoSrc }}" alt="{{ $tenant->name }}">
            @else
              <span class="logo-fallback">{{ \Illuminate\Support\Str::limit($tenant->name, 14, '') }}</span>
            @endif
          </td>
        </tr>
        <tr>
          <td class="header-center" colspan="2">
            <p class="doc-kicker">Platform Service Agreement</p>
            <h1 class="doc-title">Service &amp; Data Partnership</h1>
          </td>
        </tr>
      </table>
    </div>

    <table class="meta-row">
      <tr>
        <td>
          <span class="meta-label">Agreement No.</span>
          <span class="meta-value">{{ $agreementNumber }}</span>
        </td>
        <td>
          <span class="meta-label">Issued</span>
          <span class="meta-value">{{ $agreementDate }}</span>
        </td>
        <td>
          <span class="meta-label">Effective</span>
          <span class="meta-value">{{ $effectiveDate }}</span>
        </td>
        <td>
          <span class="meta-label">Renewal</span>
          <span class="meta-value">{{ $renewalDate }}</span>
        </td>
      </tr>
    </table>

    <h2 class="section">1. Parties</h2>
    <table class="parties">
      <tr>
        <td>
          <div class="party-label">Service Provider</div>
          <div class="party-name">Restora</div>
          <p class="party-detail">Multi-tenant restaurant operations platform</p>
          <p class="party-detail">Responsible for platform services, hosting, and data protection</p>
        </td>
        <td>
          <div class="party-label">Restaurant / Tenant</div>
          <div class="party-name">{{ $tenant->name }}</div>
          @if ($tenant->owner_name)
            <p class="party-detail">Owner: {{ $tenant->owner_name }}</p>
          @endif
          @if ($address)
            <p class="party-detail">{{ $address }}</p>
          @endif
          @if ($tenant->email)
            <p class="party-detail">{{ $tenant->email }}</p>
          @endif
          @if ($tenant->contact_number)
            <p class="party-detail">{{ $tenant->contact_number }}</p>
          @endif
        </td>
      </tr>
    </table>

    <h2 class="section">2. Purpose</h2>
    <p>
      This Agreement sets out the terms under which Restora provides digital restaurant
      services to <strong>{{ $tenant->name }}</strong> (the “Restaurant”), and under which
      the Restaurant pays for the selected product features. Both parties agree to act in
      good faith to keep guest, staff, and business data secure while delivering a reliable
      dining operations experience.
    </p>

    <h2 class="section">3. Services provided by Restora</h2>
    <p>Restora shall provide the Restaurant with access to the Restora platform, which may include:</p>
    <ul class="clauses">
      <li>Tenant website and ordering experience for the Restaurant’s brand and guests.</li>
      <li>Menu, table, order, kitchen, floor, and staff operational tools as enabled by the selected features.</li>
      <li>Hosting, updates, and reasonable platform maintenance for the contracted services.</li>
      <li>Account isolation so the Restaurant’s operational data remains associated with this tenant only.</li>
    </ul>
    <div class="highlight">
      <strong>Restora’s commitment:</strong> Restora is responsible for providing the contracted
      platform services and for applying commercially reasonable safeguards to keep Restaurant
      and guest data private and safe. Restora will not sell Restaurant guest data to third parties
      for unrelated marketing.
    </div>

    <h2 class="section">4. Data privacy &amp; security</h2>
    <ul class="clauses">
      <li>Restora will process Restaurant data only to deliver, support, and improve the platform services described in this Agreement.</li>
      <li>Access to platform administration is restricted to authorized Restora personnel and the Restaurant’s own authorized users.</li>
      <li>The Restaurant remains responsible for staff credentials, local device security, and lawful use of guest information collected through its operations.</li>
      <li>Both parties will promptly notify each other of any suspected unauthorized access related to this tenancy.</li>
    </ul>

    <h2 class="section">5. Restaurant payment obligations</h2>
    <p>
      <strong>{{ $tenant->name }}</strong> agrees to pay Restora the fees for the selected
      product features on the billing schedule below. Payment is due on each renewal /
      due date stated on the Restaurant’s subscription record. Failure to pay may result
      in service suspension under Section 7.
    </p>

    <div class="plan-box">
      <p class="plan-title">Selected features</p>
      <table class="plan-grid">
        <tr>
          <td><span class="lbl">Billing period:</span> <strong>{{ $billingPeriod }}</strong></td>
          <td><span class="lbl">Currency:</span> <strong>{{ $currency }}</strong></td>
        </tr>
        <tr>
          <td><span class="lbl">List price (total):</span> <strong>{{ number_format($listPrice, 0) }} {{ $currency }}</strong></td>
          <td><span class="lbl">Discount:</span> <strong>{{ number_format($discount, 2) }}%</strong></td>
        </tr>
        <tr>
          <td colspan="2"><span class="lbl">Amount payable each cycle:</span> <strong>{{ number_format($amount, 0) }} {{ $currency }}</strong></td>
        </tr>
      </table>
      @if (count($featureLineItems) > 0)
        <ul class="features">
          @foreach ($featureLineItems as $item)
            <li>{{ $item['name'] }} — {{ number_format($item['price'], 0) }} {{ $item['currency'] }} / cycle</li>
          @endforeach
        </ul>
      @elseif (count($features) > 0)
        <ul class="features">
          @foreach ($features as $featureName)
            <li>{{ $featureName }}</li>
          @endforeach
        </ul>
      @endif
    </div>

    <div class="footer-note">
      <table class="footer-table">
        <tr>
          <td><strong>Restora, Nexvative Technologies</strong><br>G-15, Islamabad, Pakistan</td>
          <td class="page-no">Page 1 of 2</td>
          <td class="right"><strong>{{ $tenant->name }}</strong><br>{{ $address ?: '—' }}</td>
        </tr>
      </table>
    </div>
    <div class="band-bottom"></div>
  </div>

  {{-- PAGE 2 --}}
  <div class="page">
    <div class="band"></div>

    <div class="header">
      <table class="header-table">
        <tr>
          <td class="logo-wrap">
            @if ($restoraLogoSrc)
              <img src="{{ $restoraLogoSrc }}" alt="Restora">
            @else
              <span class="logo-fallback">Restora</span>
            @endif
          </td>
          <td class="logo-wrap right">
            @if ($restaurantLogoSrc)
              <img src="{{ $restaurantLogoSrc }}" alt="{{ $tenant->name }}">
            @else
              <span class="logo-fallback">{{ \Illuminate\Support\Str::limit($tenant->name, 14, '') }}</span>
            @endif
          </td>
        </tr>
        <tr>
          <td class="header-center" colspan="2">
            <p class="doc-kicker">{{ $agreementNumber }}</p>
            <h1 class="doc-title" style="font-size:13pt;">Terms, Suspension &amp; Signatures</h1>
          </td>
        </tr>
      </table>
    </div>

    <h2 class="section">6. Billing &amp; renewals</h2>
    <ul class="clauses">
      <li>Fees renew automatically for the selected {{ strtolower($billingPeriod) }} period unless either party ends the subscription according to Restora’s platform process.</li>
      <li>Plan changes, discounts, and amounts shown in the Restora admin record for this Restaurant control the payable sum for each cycle.</li>
      <li>Taxes, bank charges, or payment gateway fees (if any) are the Restaurant’s responsibility unless Restora states otherwise in writing.</li>
    </ul>

    <h2 class="section">7. Late payment &amp; deactivation</h2>
    <div class="warn">
      <p class="warn-title">Non-payment after due date</p>
      <p style="margin:0;">
        If payment is not received within <strong>five (5) days</strong> after the due date,
        Restora has the right to <strong>temporarily deactivate</strong> the Restaurant’s
        site and related platform access. Continued non-payment may result in
        <strong>permanent deactivation</strong> of the Restaurant’s Restora tenancy,
        including suspension of ordering, staff, and guest-facing services associated
        with this agreement.
      </p>
    </div>
    <ul class="clauses">
      <li>Temporary deactivation may be lifted once outstanding dues are settled and Restora confirms reactivation.</li>
      <li>Permanent deactivation may follow prolonged non-payment or material breach, without prejudice to Restora’s right to recover unpaid amounts.</li>
      <li>Restora may notify the Restaurant’s registered email and contact numbers before or upon deactivation where reasonably practicable.</li>
    </ul>

    <h2 class="section">8. Restaurant responsibilities</h2>
    <ul class="clauses">
      <li>Provide accurate business, owner, and contact information and keep it updated in Restora.</li>
      <li>Use the platform lawfully and ensure menu, pricing, and guest communications are accurate.</li>
      <li>Pay the agreed subscription amount on time and respond promptly to billing notices.</li>
      <li>Not attempt to circumvent tenant isolation, security controls, or licensing of the Restora platform.</li>
    </ul>

    <h2 class="section">9. General</h2>
    <ul class="clauses">
      <li>This document is generated specifically for <strong>{{ $tenant->name }}</strong> and reflects the features and commercial terms on record at issuance.</li>
      <li>A signed copy uploaded by Restora’s platform administrator constitutes the executed agreement for operational purposes.</li>
      <li>If any clause is held unenforceable, the remaining clauses continue in effect.</li>
    </ul>

    <p class="closing">
      By signing below, each party confirms it has read and agrees to this Service &amp; Data Partnership Agreement.
    </p>

    <table class="signatures">
      <tr>
        <td>
          <div class="sig-card">
            <div class="sig-role">Restaurant owner signature</div>
            <div class="sig-entity">{{ strtoupper($tenant->name) }}</div>
            <div class="sig-line"></div>
            <p class="sig-caption">Signature of authorized owner / representative</p>
            <div class="sig-line" style="height:28px;"></div>
            <p class="sig-caption">Full name</p>
            <p class="sig-meta">
              Owner on record: {{ $tenant->owner_name ?: '________________' }}<br>
              Date: ____ / ____ / ________
            </p>
          </div>
        </td>
        <td>
          <div class="sig-card">
            <div class="sig-role">Restora owner signature</div>
            <div class="sig-entity">RESTORA</div>
            <div class="sig-line"></div>
            <p class="sig-caption">Signature of Restora authorized owner / representative</p>
            <div class="sig-line" style="height:28px;"></div>
            <p class="sig-caption">Full name</p>
            <p class="sig-meta">
              Platform: Restora<br>
              Date: ____ / ____ / ________
            </p>
          </div>
        </td>
      </tr>
    </table>

    <div class="footer-note">
      <table class="footer-table">
        <tr>
          <td><strong>Restora, Nexvative Technologies</strong><br>G-15, Islamabad, Pakistan</td>
          <td class="page-no">Page 2 of 2</td>
          <td class="right"><strong>{{ $tenant->name }}</strong><br>{{ $address ?: '—' }}</td>
        </tr>
      </table>
    </div>
    <div class="band-bottom"></div>
  </div>
</body>
</html>
