<?php
declare(strict_types=1);

namespace App\Util;

use GuzzleHttp\Client;
use Kernel\Exception\JSONException;

final class LocalRelease
{
    public static function latest(): ?array
    {
        $app = config('app');
        $owner = (string)($app['github_owner'] ?? '');
        $repo = (string)($app['github_repo'] ?? '');
        if ($owner === '' && $repo === '') {
            return null;
        }
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9-]{0,38}\z/', $owner)
            || !preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/', $repo) || in_array($repo, ['.', '..'], true)) {
            throw new JSONException('GitHub 发布仓库配置无效');
        }
        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo);
        try {
            $response = (new Client())->get('https://api.github.com' . $path . '/releases/latest', [
                'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'acg-faka-local'],
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 4,
                'timeout' => 10,
                'verify' => true,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new JSONException('GitHub Releases 返回 HTTP ' . $response->getStatusCode());
            }
            $data = json_decode($response->getBody()->read(1048576), true, 32, JSON_THROW_ON_ERROR);
        } catch (JSONException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new JSONException('无法读取 GitHub Releases');
        }
        $tag = $data['tag_name'] ?? null;
        if (!is_string($tag) || !preg_match('/\A[vV]?([0-9]+\.[0-9]+\.[0-9]+)\z/', $tag, $matches)
            || !empty($data['draft']) || !empty($data['prerelease'])) {
            throw new JSONException('GitHub Release 没有有效的稳定版本号');
        }
        return [
            'version' => $matches[1],
            'url' => 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/releases/tag/' . rawurlencode($tag),
        ];
    }
}
