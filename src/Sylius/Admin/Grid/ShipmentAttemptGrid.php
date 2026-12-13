<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentAttemptRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\ExactValueFilter;
use Sylius\Bundle\GridBundle\Builder\Field\DateTimeField;
use Sylius\Bundle\GridBundle\Builder\Field\StringField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\BooleanFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\DateFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\Filter;
use Sylius\Bundle\GridBundle\Builder\Filter\SelectFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin "Operation log" (R9 S3, ADR-0018 V1): a read-only list of the recorded Polkurier operations
 * (`polkurier_shipment_attempt`), newest first, to find what happened to a shipment or a correlation id.
 *
 * The field list is closed on purpose (ADR-0018 D9, "Dostęp do danych"): identity and outcome of the attempt, the
 * channel, the host and the admin who triggered it. It never shows the account key, the rejected field paths or
 * anything of the order beyond its number; recipient data is not even read. Filters accept only technical values,
 * because they end up in URLs: channel, environment, operation, result, error category, simulation, a date range and
 * the exact correlation id or order number (ExactValueFilter, never a free-text search).
 *
 * Rows come from ShipmentAttemptRepositoryInterface::createListQueryBuilder(), which joins only to-one associations,
 * read through ShipmentAttemptGridDataProvider (audit PERF-11): a COUNT of root ids with only the joins the filters
 * need, then either an id query on the attempt table plus one hydration of those ids (filters without joins) or one
 * joined page query (channel and order-number filters), plus a constant warm-up of Sylius associations per page.
 * Enum columns go through code_label.html.twig, which shows the raw
 * stored code when a value has no translation (e.g. written by a newer plugin version). There are no actions; the
 * route exposes `index` only (config/routes/admin.yaml).
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.shipment_attempt.class%', name: self::NAME)]
final class ShipmentAttemptGrid
{
    public const NAME = 'polkurier_sylius_admin_shipment_attempt';

    private const FIELD_TEMPLATES = '@PolkurierSyliusPlugin/admin/operation_log/grid/field/';

    private const LABELS = 'polkurier_sylius.ui.operation_log.';

    private const ENVIRONMENT_PREFIX = 'polkurier_sylius.ui.environment_short.';

    private const OPERATION_PREFIX = 'polkurier_sylius.ui.shipment_submission.attempt_operation.';

    private const RESULT_PREFIX = 'polkurier_sylius.ui.shipment_submission.attempt_result.';

    private const ERROR_CATEGORY_PREFIX = 'polkurier_sylius.ui.operation_log.error_category.';

    private const REFUSAL_REASON_PREFIX = 'polkurier_sylius.refusal_reason.';

    /**
     * @param class-string $channelClass resource model class of Sylius channels, for the channel filter
     */
    public function __construct(private readonly string $channelClass)
    {
    }

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder
            ->setRepositoryMethod('createListQueryBuilder')
            ->setProvider(ShipmentAttemptGridDataProvider::class)
            // Only to-one joins: no fetch-join collection, no output walkers (ADR-0018 "Dostęp do danych"). Read by
            // the default Sylius provider only; kept in case the grid goes back to it.
            ->setDriverOption('pagination', ['fetch_join_collection' => false, 'use_output_walkers' => false])
            ->setLimits([25, 50, 100])
            ->orderBy('startedAt', 'desc')
            ->withFields(
                DateTimeField::create('startedAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'started_at')
                    ->setSortable(true),
                TwigField::create('channel', self::FIELD_TEMPLATES . 'channel.html.twig')
                    ->setPath('.')
                    ->setLabel('sylius.ui.channel'),
                TwigField::create('environment', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'environment')
                    ->setOption('vars', ['prefix' => self::ENVIRONMENT_PREFIX]),
                TwigField::create('operation', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'operation')
                    ->setOption('vars', ['prefix' => self::OPERATION_PREFIX]),
                TwigField::create('result', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'result')
                    ->setOption('vars', ['prefix' => self::RESULT_PREFIX]),
                TwigField::create('errorCategory', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'error_category_label')
                    ->setOption('vars', ['prefix' => self::ERROR_CATEGORY_PREFIX]),
                // ADR-0029: the recognised reason code only, translated; the API's own text is never in the log.
                TwigField::create('refusalReason', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'refusal_reason')
                    ->setOption('vars', ['prefix' => self::REFUSAL_REASON_PREFIX]),
                TwigField::create('apiError', self::FIELD_TEMPLATES . 'api_error.html.twig')
                    ->setPath('.')
                    ->setLabel(self::LABELS . 'api_error'),
                TwigField::create('simulated', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setLabel(self::LABELS . 'simulated'),
                StringField::create('host')
                    ->setLabel(self::LABELS . 'host'),
                TwigField::create('adminUser', self::FIELD_TEMPLATES . 'admin_user.html.twig')
                    ->setLabel(self::LABELS . 'admin_user'),
                TwigField::create('correlationId', self::FIELD_TEMPLATES . 'correlation_id.html.twig')
                    ->setLabel(self::LABELS . 'correlation_id'),
                TwigField::create('order', self::FIELD_TEMPLATES . 'order.html.twig')
                    ->setPath('.')
                    ->setLabel(self::LABELS . 'order'),
                DateTimeField::create('finishedAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'finished_at'),
            )
            ->withFilters(
                EntityFilter::create('channel', $this->channelClass, fields: [ShipmentAttemptRepositoryInterface::ALIAS_CHANNEL . '.id'])
                    ->setLabel('sylius.ui.channel'),
                SelectFilter::create('environment', self::choices(ApiEnvironment::cases(), self::ENVIRONMENT_PREFIX))
                    ->setLabel(self::LABELS . 'environment'),
                SelectFilter::create('operation', self::choices(AttemptOperation::cases(), self::OPERATION_PREFIX))
                    ->setLabel(self::LABELS . 'operation'),
                SelectFilter::create('result', self::choices(AttemptResult::cases(), self::RESULT_PREFIX))
                    ->setLabel(self::LABELS . 'result'),
                SelectFilter::create('errorCategory', self::choices(ApiErrorCategory::cases(), self::ERROR_CATEGORY_PREFIX))
                    ->setLabel(self::LABELS . 'error_category_label'),
                BooleanFilter::create('simulated')
                    ->setLabel(self::LABELS . 'simulated'),
                DateFilter::create('startedAt')
                    ->setLabel(self::LABELS . 'started_at'),
                Filter::create('correlationId', ExactValueFilter::TYPE)
                    ->setLabel(self::LABELS . 'correlation_id'),
                Filter::create('orderNumber', ExactValueFilter::TYPE)
                    ->setOptions(['field' => ShipmentAttemptRepositoryInterface::ALIAS_ORDER . '.number'])
                    ->setLabel(self::LABELS . 'order_number'),
            );
    }

    /**
     * Filter choices of a string-backed enum: translation key => stored value.
     *
     * @param list<\BackedEnum> $cases
     *
     * @return array<string, string>
     */
    private static function choices(array $cases, string $prefix): array
    {
        $choices = [];
        foreach ($cases as $case) {
            $choices[$prefix . $case->value] = (string) $case->value;
        }

        return $choices;
    }
}
