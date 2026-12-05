<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Tenant;
use BaconQrCode\Common\ErrorCorrectionLevel as BaconErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Encoder\QrCode as EncodedQrCode;

class QrCodeService
{
    public function __construct(
        protected TenantUrlBuilder $urls,
    ) {}

    /**
     * Absolute URL encoded into a table QR.
     */
    public function tablePayload(DiningTable $table): string
    {
        return $this->urls->tableScanUrl($table);
    }

    /**
     * Absolute URL encoded into the restaurant (door) QR.
     */
    public function restaurantPayload(Tenant $tenant): string
    {
        return $this->urls->restaurantQrUrl($tenant);
    }

    /**
     * @return array{svg: string, data_uri: string, payload: string}
     */
    public function forTable(DiningTable $table, int $size = 280): array
    {
        return $this->render($this->tablePayload($table), $size);
    }

    /**
     * @return array{svg: string, data_uri: string, payload: string}
     */
    public function forRestaurant(Tenant $tenant, int $size = 320): array
    {
        return $this->render($this->restaurantPayload($tenant), $size);
    }

    /**
     * SVG for on-screen preview + PNG data URI for DomPDF (inline SVG paths do not render).
     *
     * @return array{svg: string, data_uri: string, payload: string}
     */
    public function render(string $payload, int $size = 280): array
    {
        $bacon = Encoder::encode($payload, BaconErrorCorrectionLevel::L(), Encoder::DEFAULT_BYTE_MODE_ENCODING);
        $svg = $this->matrixToSvg($bacon, $size);
        $png = $this->matrixToPng($bacon, $size);

        return [
            'svg' => $svg,
            'data_uri' => 'data:image/png;base64,'.base64_encode($png),
            'payload' => $payload,
        ];
    }

    protected function matrixToSvg(EncodedQrCode $qrCode, int $size): string
    {
        $matrix = $qrCode->getMatrix();
        $modules = $matrix->getWidth();
        $margin = 2;
        $outer = $modules + (2 * $margin);
        $path = '';

        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M'.($x + $margin).','.($y + $margin).'h1v1h-1z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'"'
            .' viewBox="0 0 '.$outer.' '.$outer.'" shape-rendering="crispEdges">'
            .'<rect width="100%" height="100%" fill="#fff"/>'
            .'<path fill="#000" d="'.$path.'"/>'
            .'</svg>';
    }

    protected function matrixToPng(EncodedQrCode $qrCode, int $size): string
    {
        $matrix = $qrCode->getMatrix();
        $modules = $matrix->getWidth();
        $margin = 2;
        $outer = $modules + (2 * $margin);
        $scale = max(1, (int) floor($size / $outer));
        $pixel = $outer * $scale;

        $image = imagecreatetruecolor($pixel, $pixel);
        if ($image === false) {
            return '';
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        if ($white === false || $black === false) {
            imagedestroy($image);

            return '';
        }

        imagefilledrectangle($image, 0, 0, $pixel - 1, $pixel - 1, $white);

        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $x0 = ($x + $margin) * $scale;
                    $y0 = ($y + $margin) * $scale;
                    imagefilledrectangle($image, $x0, $y0, $x0 + $scale - 1, $y0 + $scale - 1, $black);
                }
            }
        }

        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return is_string($png) ? $png : '';
    }
}
