<?php

namespace App\Services\Ai;

class ChatSourceLinks
{
    public function sources(array $documents): array
    {
        $sources = array_map(fn ($d) => ['id' => $d['document_id'], 'title' => $d['title'], 'url' => $d['source']], $documents);
        if (in_array('official-contacts', array_column($documents, 'document_id'), true)) foreach (config('ai_chat.support_channels', []) as $id => $url) $sources[] = ['id' => 'contact-'.$id, 'title' => ucfirst($id).' chính thức', 'url' => $url];
        return $sources;
    }

    public function resolve(string $text, array $documents): string
    {
        $byId = array_column($this->sources($documents), 'url', 'id');
        $allowed = array_values($byId);
        return preg_replace_callback('/\[([^\]\n]+)\]\(([^\n]*?)\)/u', function ($m) use ($byId, $allowed) {
            $url = trim($m[2]);
            if (str_starts_with($url, 'source:')) $url = $byId[substr($url, 7)] ?? '';
            // No guessing of corrupted paths, domains or hash values. Only IDs and exact canonical URLs.
            return in_array($url, $allowed, true) ? '['.$m[1].']('.$url.')' : $m[1];
        }, $text);
    }
}
