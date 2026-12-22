<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class AppRedirectController extends Controller
{
    public function open(Request $request)
    {
        $appUrl = rtrim(config('app.url'), '/');
        $webUrl = $request->query('web');
        $deepUrl = $request->query('deep');

        if (! is_string($webUrl) || ! $this->isSameAppHost($webUrl, $appUrl)) {
            $webUrl = $appUrl.'/login';
        }

        if (! is_string($deepUrl) || ! str_starts_with($deepUrl, 'agro365://')) {
            $deepUrl = 'agro365://home';
        }

        if (auth()->check()) {
            return redirect($webUrl);
        }

        return view('app.open', compact('webUrl', 'deepUrl'));
    }

    private function isSameAppHost(string $url, string $appUrl): bool
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        $target = parse_url($url);
        $expected = parse_url($appUrl);

        if (! $target || ! $expected || empty($target['host']) || empty($expected['host'])) {
            return false;
        }

        if (isset($target['user']) || isset($target['pass'])) {
            return false;
        }

        $targetScheme = strtolower($target['scheme'] ?? '');
        $expectedScheme = strtolower($expected['scheme'] ?? 'https');

        return $targetScheme === $expectedScheme
            && strtolower($target['host']) === strtolower($expected['host']);
    }
}
