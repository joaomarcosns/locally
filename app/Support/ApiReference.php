<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\ExportController;
use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Example;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;

final class ApiReference implements DocumentTransformer
{
    private const GROUPS = [
        'Status' => 'Service status',
        'Project' => 'Projects',
        'Key' => 'Keys and translations',
        'Export' => 'Export translations',
        'Import' => 'Import translations',
        'Delivery' => 'Public delivery',
        'Branch' => 'Translation branches',
        'KeyScreenshot' => 'Screenshots',
        'AuditEvent' => 'Audit events',
    ];

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $document->secure(SecurityScheme::http('bearer', 'lcl_...'));
        $document->tags = array_map(fn ($name) => new Tag($name), array_values(self::GROUPS));

        // Scramble cannot infer middleware errors or the shared exception renderer.
        $problem = $document->components->addSchema('ProblemDetails', Schema::fromType((new ObjectType)
            ->addProperty('type', new StringType)
            ->addProperty('title', new StringType)
            ->addProperty('status', new IntegerType)
            ->addProperty('detail', new StringType)
            ->addProperty('errors', (new ObjectType)->additionalProperties((new ArrayType)->setItems(new StringType)))
            ->setRequired(['type', 'title', 'status'])));

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $group = $operation->tags[0] ?? '';
                if (isset(self::GROUPS[$group])) {
                    $operation->setTags([self::GROUPS[$group]]);
                }
                $examples = ['project' => 'checkout-app', 'locale' => 'pt-BR', 'key' => 'checkout:button.pay'];
                foreach ($operation->parameters as $parameter) {
                    if ($parameter instanceof Parameter && $parameter->in === 'path' && isset($examples[$parameter->name]) && $group !== 'Delivery') {
                        $parameter->example($examples[$parameter->name]);
                    }
                }

                if (in_array($group, ['Key', 'KeyScreenshot'], true) || $operation->operationId === 'v1.imports.store') {
                    $operation->addParameters([Parameter::make('branch', 'query')
                        ->setSchema(Schema::fromType(new StringType))
                        ->description('Translation branch. Defaults to main.')
                        ->example('feature-login')]);
                }
                $missing = $operation->security === [] ? [] : [401, 403, 404];
                if ($group === 'Branch' && ! str_ends_with($operation->operationId, '.index')) {
                    $missing[] = 422;
                }
                $responses = [];
                foreach ($operation->responses as $entry) {
                    $response = $entry instanceof Reference ? $entry->resolve() : $entry;
                    $responses[$response->code] = $response;
                }
                foreach (array_diff($missing, array_keys($responses)) as $status) {
                    $operation->addResponse($responses[$status] = Response::make($status));
                }
                foreach ($responses as $response) {
                    $description = match ($response->code) {
                        401 => 'Missing, expired or invalid project token.',
                        403 => 'The token lacks the required scope.',
                        404 => 'Resource not found or outside the project.',
                        409 => 'Conflict. Check the current version or merge conflicts before retrying.',
                        422 => 'Validation failed. Check the errors by field.',
                        429 => 'Rate limit reached. Wait before retrying.',
                        default => null,
                    };
                    if ($description !== null) {
                        $response->content = [];
                        $response->setDescription($description)->setContent('application/problem+json', $problem);
                    } elseif ($group === 'Export' && $response->code === 200) {
                        $this->exportExamples($response);
                    }
                }
            }
        }
    }

    private function exportExamples(Response $response): void
    {
        $media = [];
        foreach (ExportController::CONTENT_TYPES as $format => $type) {
            $json = $type === 'application/json';
            $media[$type] ??= new MediaType(Schema::fromType($json ? new ObjectType : new StringType));
            $body = TranslationFile::render(['checkout:button.pay' => 'Pagar agora'], $format, 'pt-BR', ['checkout:button.pay' => 'Pay now'], 'en');
            $media[$type]->addExample($format, new Example($json ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : $body, $format));
        }
        $response->content = $media;
        $response->setDescription('Translation file in the requested format. Defaults to nested JSON.');
    }
}
