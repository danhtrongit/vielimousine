<?php
declare(strict_types=1);

namespace Vie\Http\Controllers\ApiAccess;

use Vie\Docs\OpenApiDocument;

final class DocsController
{
    /** Tài liệu OpenAPI thô: endpoint duy nhất không bọc ResponseEnvelope. */
    public static function openapi(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response(OpenApiDocument::build(untrailingslashit(rest_url(VIE_API_NAMESPACE))));
    }
}
