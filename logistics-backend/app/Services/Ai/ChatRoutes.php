<?php

namespace App\Services\Ai;

class ChatRoutes
{
    public const URLS = ['services'=>'/dich-vu','register'=>'/dang-ky','login'=>'/dang-nhap','password_recovery'=>'/quen-mat-khau','cart'=>'/tai-khoan/gio-hang','addresses'=>'/tai-khoan/dia-chi','purchase'=>'/tai-khoan/tao-don','orders'=>'/tai-khoan/don-mua-ho/','tracking'=>'/tai-khoan/tra-cuu/','payments'=>'/tai-khoan/thanh-toan-don/','wallet'=>'/tai-khoan/vi/','support'=>'/tai-khoan/ho-tro/','support_create'=>'/tai-khoan/ho-tro/?create=1','help'=>'/huong-dan','contacts'=>'/#ho-tro','extension'=>'/huong-dan/cong-cu-dat-hang'];

    public function forTopic(string $topic, ?string $route, string $fallback): string
    {
        $allowed = ['services'=>['services','help'],'account_access'=>['register','login','password_recovery'],'cart'=>['cart','purchase','orders'],'address'=>['addresses'],'purchase'=>['purchase','cart','orders'],'warehouse'=>['tracking','support'],'delivery'=>['payments','tracking','support'],'payments'=>['payments','wallet'],'support'=>['support','support_create'],'refunds'=>['support'],'contacts'=>['contacts'],'extension'=>['extension','purchase']];
        if ($topic === 'purchase') $allowed[$topic] = array_merge($allowed[$topic], ['services','help']);
        if ($topic === 'navigation') $allowed[$topic] = ['orders','tracking','purchase','cart','wallet','payments','addresses','support','help'];
        return $route && in_array($route, $allowed[$topic] ?? [], true) ? self::URLS[$route] : $fallback;
    }
}
