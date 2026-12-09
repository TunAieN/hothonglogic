<?php

namespace App\Services\Ai;

/** Degraded public guidance only: never a substitute for an authenticated lookup. */
class PublicKnowledgeFallback
{
    public function reply(array $sources): ?array
    {
        $source = $sources[0] ?? null;
        if (! $source || ($source['score'] ?? 0) < 0.75 || ! app(KnowledgeRetriever::class)->approved($source)) return null;
        if (isset($sources[1]) && $source['score'] - ($sources[1]['score'] ?? 0) < 0.08) return null;
        $url = app(ChatRoutes::class)->forTopic($source['topic'] ?? '', null, $source['source']);
        return [
            'text'=>'Kết nối AI đang gián đoạn. Dưới đây là tài liệu công khai đã xác minh liên quan đến câu hỏi; bạn có thể mở hướng dẫn hoặc liên hệ nhân viên.',
            'cards'=>[['type'=>'data','title'=>$source['title'],'fields'=>['Hướng dẫn'=>$source['content']],'url'=>$url]],
            'sources'=>[['id'=>$source['document_id'],'title'=>$source['title'],'url'=>$url]],
            'model'=>'verified-public-sources','fallback'=>true,'fallback_kind'=>'public_sources','degraded'=>true,
        ];
    }
}
