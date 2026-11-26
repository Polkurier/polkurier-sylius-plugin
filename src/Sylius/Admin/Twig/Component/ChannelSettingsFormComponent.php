<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Sylius\Bundle\UiBundle\Twig\Component\ResourceFormComponentTrait;
use Sylius\Bundle\UiBundle\Twig\Component\TemplatePropTrait;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * Channel settings form as a live component (ADR-0010, decision 5): choosing the active environment
 * shows the production warning and the confirmation at once.
 *
 * Unlike Sylius' ResourceFormComponent, the form element gets no data-model, so a field becomes a
 * live model only where the template binds it explicitly: the environment and the confirmation. The
 * channel and both profiles (URL, login, token) are not models and are left alone by re-renders
 * (data-live-ignore), so an entered token never reaches the component props, the request or the
 * HTML. A re-render submits the form to the component only; saving stays with the resource controller.
 *
 * @internal
 */
#[AsLiveComponent]
final class ChannelSettingsFormComponent
{
    use TemplatePropTrait;

    /** @use ResourceFormComponentTrait<ChannelSettingsInterface> */
    use ResourceFormComponentTrait {
        initialize as public __construct;
    }

    /** Replaces the trait's form-wide model: only the explicitly bound fields are sent on a re-render. */
    protected function getDataModelValue(): null
    {
        return null;
    }
}
