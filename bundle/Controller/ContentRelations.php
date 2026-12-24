<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\Controller;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Contracts\HttpCache\ResponseTagger\ResponseTagger;
use Ibexa\HttpCache\Handler\TagHandler;
use Netgen\IbexaSiteApi\API\Values\Content;
use Netgen\IbexaSiteApi\Core\Site\Plugins\FieldType\RelationResolver\Registry as RelationResolverRegistry;
use Netgen\OpenApiIbexa\Page\ContentList;
use Netgen\OpenApiIbexa\Page\Output\OutputVisitor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function json_encode;
use function max;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

final class ContentRelations extends Controller
{
    public function __construct(
        private ConfigResolverInterface $configResolver,
        private ResponseTagger $responseTagger,
        private OutputVisitor $outputVisitor,
        private RelationResolverRegistry $relationResolverRegistry,
        private TagHandler $tagHandler,
        private int $defaultLimit,
    ) {}

    public function __invoke(Request $request, Content $content, string $fieldIdentifier, int $maxPerPage, int $currentPage): JsonResponse
    {
        $currentPage = max($currentPage, 1);

        if ($maxPerPage < 1) {
            $maxPerPage = $this->defaultLimit;
        }

        $relatedContent = $content->filterFieldRelations(
            $fieldIdentifier,
            $request->query->all('contentTypes'),
            $maxPerPage,
            $currentPage,
        );

        $data = $this->outputVisitor->visit(new ContentList($relatedContent));

        $response = new JsonResponse(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            Response::HTTP_OK,
            [],
            true,
        );

        $this->configureCache($this->configResolver, $response);

        foreach ($content->getLocations() as $location) {
            $this->responseTagger->tag($location->innerLocation);
        }

        $this->responseTagger->tag($content->contentInfo->innerContentInfo);

        // Hidden and otherwise omitted relations are not visited, so tag all of them from the field value.
        $field = $content->getField($fieldIdentifier);
        $relationResolver = $this->relationResolverRegistry->get($field->fieldTypeIdentifier);
        $this->tagHandler->addContentTags($relationResolver->getRelationIds($field));

        return $response;
    }
}
