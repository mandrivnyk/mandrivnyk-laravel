<?php

namespace App\Modules\Rental\Etl;

/**
 * Counters printed by `rental:catalogue:features:import` — P-89.
 */
class FeatureImportSummary
{
    public int $types = 0;

    public int $typeTranslationsRu = 0;

    public int $productsTyped = 0;

    public int $attributes = 0;

    /** Of `$attributes`: 2d./3d. containers (P-95). */
    public int $containers = 0;

    /** Of `$attributes`: components that now know their container. */
    public int $components = 0;

    public int $attributeTranslationsRu = 0;

    public int $attributeTranslationsUk = 0;

    public int $typeAttributeLinks = 0;

    /** Of `$typeAttributeLinks`: links that stand on a container. */
    public int $typeAttributeLinksOnContainers = 0;

    public int $options = 0;

    public int $booleanOptions = 0;

    public int $optionTranslationsRu = 0;

    public int $optionTranslationsUk = 0;

    public int $values = 0;

    public int $valuesOnVariants = 0;

    /** Rows deleted because legacy no longer has them (a re-run after a legacy change). */
    public int $valuesPruned = 0;
}
