<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use craft\db\Query;
use craft\db\Table;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExternalUse;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;
use yii\base\InvalidArgumentException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/** Protected Assets: the rules, and adding, changing and removing them. */
class ProtectionController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_ASSETS,
            'save' => AssetMonitor::PERMISSION_PROTECT,
            'toggle' => AssetMonitor::PERMISSION_PROTECT,
            'delete' => AssetMonitor::PERMISSION_PROTECT,
        ];
    }

    protected function postActions(): array
    {
        return ['save', 'toggle', 'delete'];
    }

    public function actionIndex(): Response
    {
        $user = $this->user();
        $plugin = $this->plugin();
        $type = $this->queryChoice('type', array_map(static fn(ProtectionType $t): string => $t->value, ProtectionType::cases()));
        $query = $plugin->getProtection()->listQuery($user)->select(['rules.*', 'assets.filename'])->andFilterWhere(['rules.type' => $type]);
        $pageSize = $plugin->getSettings()->pageSize;
        $page = $this->queryInt('page', 1);
        $total = (int)(clone $query)->count();
        $rules = $query->orderBy(['rules.id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all();
        $users = (new Query())->select(['id', 'username', 'fullName'])->from(Table::USERS)->where(['id' => array_filter(array_column($rules, 'createdById'))])->indexBy('id')->all();

        foreach ($rules as &$rule) {
            $rule['label'] = $plugin->getProtection()->describe($rule);
            $creator = $users[$rule['createdById']] ?? null;
            $rule['createdBy'] = $creator ? ($creator['fullName'] ?: $creator['username']) : null;
            $rule['expired'] = $rule['expiresAt'] !== null && strtotime($rule['expiresAt'] . ' UTC') <= time();
        }

        return $this->renderTemplate('asset-monitor/protected/_index', [
            'rules' => $rules,
            'pageInfo' => $this->pageInfo($total, $page, $pageSize),
            'type' => $type,
            'types' => ProtectionType::cases(),
            'categories' => ExternalUse::cases(),
            'volumes' => $this->viewableVolumes(),
            'protectedTotals' => $plugin->getStorage()->totals($user)['protected'],
            'minAge' => $plugin->getSettings()->minAssetAgeDays,
            'canManage' => $this->can(AssetMonitor::PERMISSION_PROTECT),
        ]);
    }

    public function actionSave(): ?Response
    {
        $type = ProtectionType::from($this->bodyChoice('type', array_map(static fn(ProtectionType $t): string => $t->value, ProtectionType::cases())));
        $values = [
            'type' => $type->value,
            'category' => $this->bodyChoice('category', array_map(static fn(ExternalUse $c): string => $c->value, ExternalUse::cases())),
            'reason' => $this->bodyText('reason'),
            'pattern' => $this->bodyText('pattern', 255),
        ];

        if ($type === ProtectionType::VOLUME || $type === ProtectionType::FOLDER) {
            $values['volumeId'] = $this->bodyInt('volumeId');

            if (!in_array($values['volumeId'], $this->plugin()->getAccess()->viewableVolumeIds($this->user()), true)) {
                throw new ForbiddenHttpException();
            }
        }

        if ($type === ProtectionType::FOLDER) {
            $path = trim($values['pattern'], '/');
            $volume = Craft::$app->getVolumes()->getVolumeById($values['volumeId']);
            $folder = $volume !== null ? Craft::$app->getAssets()->findFolder(['volumeId' => $volume->id, 'path' => $path === '' ? '' : $path . '/']) : null;
            $folder ??= $path === '' && $volume !== null ? Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id) : null;

            if ($folder === null) {
                return $this->asFailure(Craft::t('asset-monitor', 'There is no folder “{path}” in that volume.', ['path' => $path]));
            }

            $values['folderId'] = $folder->id;
        }

        if ($type === ProtectionType::ASSET) {
            $values['assetId'] = $this->bodyInt('assetId');

            if (!$this->plugin()->getAssetList()->query([], $this->user())->andWhere(['assets.id' => $values['assetId']])->exists()) {
                throw new ForbiddenHttpException();
            }
        }

        $expires = $this->bodyText('expiresAt', 10);

        if ($expires !== '') {
            $values['expiresAt'] = \DateTime::createFromFormat('!Y-m-d', $expires) ?: throw new \yii\web\BadRequestHttpException('Invalid date.');
        }

        try {
            $this->plugin()->getProtection()->add($values, $this->user());
        } catch (InvalidArgumentException $exception) {
            return $this->asFailure($exception->getMessage());
        }

        return $this->asSuccess(Craft::t('asset-monitor', 'Protection added.'));
    }

    public function actionToggle(): ?Response
    {
        $id = $this->bodyInt('ruleId');
        $this->requireVisibleRule($id);
        $this->plugin()->getProtection()->update($id, ['enabled' => (bool)$this->request->getBodyParam('enabled')], $this->user());

        return $this->asSuccess(Craft::t('asset-monitor', 'Protection updated.'));
    }

    public function actionDelete(): ?Response
    {
        $id = $this->bodyInt('ruleId');
        $this->requireVisibleRule($id);
        $this->plugin()->getProtection()->remove($id, $this->user());

        return $this->asSuccess(Craft::t('asset-monitor', 'Protection removed.'));
    }

    private function requireVisibleRule(int $id): void
    {
        if (!$this->plugin()->getProtection()->listQuery($this->user())->andWhere(['rules.id' => $id])->exists()) {
            throw new ForbiddenHttpException();
        }
    }
}
