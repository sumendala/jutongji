<?php
declare(strict_types=1);
/* 聚统计 · 地域解析
 *
 * 采集当场用「只在内存里的明文 IP」查离线 ip2region 库，只把推断出的
 * 国家 / 省 / 市名交给 collect.php 写进 visits。明文 IP 不落盘，
 * 也不发给任何第三方查询服务（所以叫「离线」库）。
 *
 * 依赖：
 *   lib/xdb/Searcher.class.php   ip2region 官方 PHP 客户端（Apache-2.0）
 *   /path/to/utongji-data/ip2region_v4.xdb   数据文件，放在 webroot 外
 *
 * 铁律：任何异常 / 缺文件 / IPv6 / 查不到，都返回空数组，
 *       绝不让地域查询影响 PV 写入。地域是「锦上添花」的维度。
 *
 * CLI 自测：php lib/region.php 114.114.114.114
 */
require_once __DIR__ . '/xdb/Searcher.class.php';

if (!defined('UT_REGION_XDB')) {
    define('UT_REGION_XDB', '/path/to/utongji-data/ip2region_v4.xdb');
}

/** 常见国家名中文化；未收录的保留原文，不猜。 */
function ut_region_country_zh(string $c): string {
    $map = [
        'China' => '中国', 'United States' => '美国', 'USA' => '美国', 'US' => '美国',
        'Japan' => '日本', 'Korea' => '韩国', 'South Korea' => '韩国',
        'Republic of Korea' => '韩国', 'Singapore' => '新加坡', 'Germany' => '德国',
        'United Kingdom' => '英国', 'UK' => '英国', 'Canada' => '加拿大',
        'Australia' => '澳大利亚', 'Russia' => '俄罗斯', 'France' => '法国',
        'Netherlands' => '荷兰', 'India' => '印度', 'Brazil' => '巴西',
        'Vietnam' => '越南', 'Thailand' => '泰国', 'Malaysia' => '马来西亚',
        'Indonesia' => '印度尼西亚', 'Philippines' => '菲律宾', 'Italy' => '意大利',
        'Spain' => '西班牙', 'Switzerland' => '瑞士', 'Sweden' => '瑞典',
        'Poland' => '波兰', 'Turkey' => '土耳其', 'United Arab Emirates' => '阿联酋',
        'Mexico' => '墨西哥', 'Argentina' => '阿根廷', 'South Africa' => '南非',
        'New Zealand' => '新西兰', 'Egypt' => '埃及', 'Pakistan' => '巴基斯坦',
        'Bangladesh' => '孟加拉国', 'Nigeria' => '尼日利亚', 'Ukraine' => '乌克兰',
        'Israel' => '以色列', 'Saudi Arabia' => '沙特阿拉伯', 'Ireland' => '爱尔兰',
        'Austria' => '奥地利', 'Belgium' => '比利时', 'Denmark' => '丹麦',
        'Finland' => '芬兰', 'Norway' => '挪威', 'Portugal' => '葡萄牙',
        'Greece' => '希腊', 'Czechia' => '捷克', 'Czech Republic' => '捷克',
        'Romania' => '罗马尼亚', 'Hungary' => '匈牙利', 'Chile' => '智利',
        'Colombia' => '哥伦比亚', 'Peru' => '秘鲁', 'Kazakhstan' => '哈萨克斯坦',
        'Mongolia' => '蒙古', 'Cambodia' => '柬埔寨', 'Myanmar' => '缅甸',
        'Laos' => '老挝', 'Nepal' => '尼泊尔', 'Sri Lanka' => '斯里兰卡',
    ];
    return $map[$c] ?? $c;
}

/**
 * ip2region v4 返回格式：国家|省份|城市|ISP|国家码，缺值用 "0"。
 * 例：中国|广东省|广州市|电信|CN
 *     United States|California|0|Google LLC|US
 *     中国|香港特别行政区|0|阿里|CN
 */
function ut_region_normalize(string $raw): array {
    $p = array_pad(explode('|', $raw), 5, '');
    $country = trim($p[0]);
    $province = trim($p[1]);
    $city = trim($p[2]);
    $isp = trim($p[3]);
    foreach (['country', 'province', 'city', 'isp'] as $k) {
        if ($$k === '0' || $$k === '-') $$k = '';
    }

    /* 中国香港 / 中国澳门 / 中国台湾：无论库里国家字段写成什么，
     * 一律归入中国，省份统一用规范名称，避免出现独立国家表述。 */
    $hay = strtolower($country . ' ' . $province);
    if (preg_match('/hong ?kong|香港/u', $hay)) {
        $country = '中国'; $province = '中国香港';
    } elseif (preg_match('/macao|macau|澳门/u', $hay)) {
        $country = '中国'; $province = '中国澳门';
    } elseif (preg_match('/taiwan|台湾/u', $hay)) {
        $country = '中国'; $province = '中国台湾';
    } else {
        $country = ut_region_country_zh($country);
    }

    return ['country' => $country, 'province' => $province,
            'city' => $city, 'isp' => $isp];
}

/** 给采集链路用的唯一入口，返回空数组表示「未知」。 */
function ut_region(string $ip): array {
    $empty = ['country' => '', 'province' => '', 'city' => '', 'isp' => ''];
    $ip = trim($ip);
    if ($ip === '' || strpos($ip, ':') !== false) return $empty;   // IPv6 暂不支持
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $empty;
    if (!is_readable(UT_REGION_XDB)) return $empty;
    try {
        $s = \ip2region\xdb\Searcher::newWithFileOnly(
            \ip2region\xdb\IPv4::default(), UT_REGION_XDB);
        $raw = $s->search($ip);
        $s->close();
        if (!is_string($raw) || $raw === '') return $empty;
        return ut_region_normalize($raw);
    } catch (\Throwable $e) {
        return $empty;   // 查库失败绝不能让 PV 丢掉
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][1])) {
    foreach (array_slice($_SERVER['argv'], 1) as $a) {
        echo $a . ' => ' . json_encode(ut_region($a), JSON_UNESCAPED_UNICODE) . "\n";
    }
}
