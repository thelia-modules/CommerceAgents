<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Model\AiConnection;
use Thelia\Model\AiModel;
use Thelia\Model\AiTierAssignment;

/**
 * The rows of a shop whose AI is set up: a connection, and a model of it for every range.
 */
final class AiConnectionRows
{
    public static function serveEveryRange(?string $checkError = null): void
    {
        $connection = (new AiConnection())
            ->setCode('test-connection')
            ->setTitle('Test connection')
            ->setProvider('mistral')
            ->setJurisdiction('eu')
            ->setActive(true)
            ->setCheckedAt(null === $checkError ? null : new \DateTime())
            ->setCheckError($checkError);
        $connection->save();

        foreach (['fast', 'standard', 'advanced'] as $tier) {
            $model = (new AiModel())->setProvider('mistral')->setName('test-'.$tier)->setActive(true)->setSupportsTools(true)->setSupportsStreaming(true);
            $model->save();
            (new AiTierAssignment())->setTier($tier)->setConnectionId($connection->getId())->setModelId($model->getId())->save();
        }
    }
}
