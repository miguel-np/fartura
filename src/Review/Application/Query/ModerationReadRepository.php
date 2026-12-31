<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Shared\Application\ModerationOverviewReader;

interface ModerationReadRepository extends ModerationOverviewReader
{
    /** @return list<array{id:string,rating:?int,body:?string,created_at:string,author_email:string,slug:?string,content_locale:?string,title:?string}> */
    public function pendingReviews(string $query = '', ?int $rating = null, int $limit = 100): array;

    /** @return list<array{id:string,target_type:string,target_id:string,target_title:?string,target_slug:?string,target_locale:?string,review_body:?string,reason:string,status:string,reporter_email:string,created_at:string,resolved_by:?string,resolved_at:?string,moderation_visibility:string}> */
    public function reports(string $query = '', ?string $status = null, int $limit = 100): array;

    public function totalReports(): int;
}
