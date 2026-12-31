<?php

namespace Layerok\RestApi;

use Layerok\Restapi\Classes\CatalogCache;
use Layerok\Restapi\Classes\Sort\Category;
use Layerok\RestApi\Classes\Customer\DefaultSignUpHandler;
use OFFLINE\Mall\Classes\CategoryFilter\SortOrder\Bestseller;
use OFFLINE\Mall\Classes\Customer\SignUpHandler;
use System\Classes\PluginBase;
use Config;
use Fruitcake\Cors\HandleCors;
use Fruitcake\Cors\CorsServiceProvider;
use Illuminate\Contracts\Http\Kernel;
use Event;
use RainLab\User\Models\User;

/**
 * RestApi Plugin Information File
 */
class Plugin extends PluginBase
{
    public $require = ['OFFLINE.Mall', 'Layerok.BaseCode', 'ReaZzon.JWTAuth'];

    public function pluginDetails()
    {
        return [
            'name' => 'RestApi',
            'description' => 'No description provided yet...',
            'author' => 'Layerok',
            'icon' => 'icon-leaf'
        ];
    }

    public function register() {}

    public function boot()
    {
        $this->flushCatalogCacheOnMenuChanges();

        User::extend(function ($model) {
            $model->addFillable(['bonuses']);

            $model->rules = [
                'avatar'   => 'nullable|image|max:4000',
                'username' => 'required|between:2,255|unique:users',
                'password' => 'required:create|between:8,255|confirmed',
                'password_confirmation' => 'required_with:password|between:8,255',

                'email' => 'nullable|email|between:2,255|unique:users,email,NULL,id,deleted_at,NULL',
                'phone' => 'nullable|between:6,255|unique:users,phone,NULL,id,deleted_at,NULL',
            ];

            $model->bindEvent('model.beforeValidate', function () use ($model) {
                if (empty($model->email) && empty($model->phone)) {
                    throw new \ValidationException([
                        'email' => 'Either email or phone is required.',
                    ]);
                }
            });
        });
        Event::listen('offline.mall.extendSortOrder', function () {
            return [
                'default' => new Bestseller(),
                'category' => new Category(),
            ];
        });

        $this->app->bind(SignUpHandler::class, function () {
            return new DefaultSignUpHandler();
        });

        Config::set('cors', Config::get('layerok.restapi::cors'));

        $this->app->register(CorsServiceProvider::class);

        $this->app[Kernel::class]->pushMiddleware(HandleCors::class);
    }
    public function registerSettings()
    {
        return [
            'settings' => [
                'label' => 'Bonus settings',
                'description' => 'Manage bonus settings.',
                'category' => 'Bonus',
                'icon' => 'icon-cog',
                'class' => \Layerok\RestApi\Models\Settings::class,
                'order' => 500,
                'keywords' => 'bonus',
            ],
            'order_settings' => [
                'label' => 'Настройки заказов',
                'description' => 'Минимальная сумма заказа на самовывоз.',
                'category' => 'Заказы',
                'icon' => 'icon-shopping-cart',
                'class' => \Layerok\RestApi\Models\OrderSettings::class,
                'order' => 505,
                'keywords' => 'order takeaway самовывоз минимальная сумма',
            ],
            'app_version_settings' => [
                'label' => 'Allowed Mobile Versions Settings',
                'description' => 'Manage app versions.',
                'category' => 'Mobile App',
                'icon' => 'icon-cog',
                'class' => \Layerok\RestApi\Models\AppVersionSettings::class,
                'order' => 510,
                'keywords' => 'version',
            ],
            'contacts_settings' => [
                'label' => 'Change Contacts links',
                'description' => 'Change Contacts links.',
                'category' => 'Contacts',
                'icon' => 'icon-cog',
                'class' => \Layerok\RestApi\Models\ContactsSettings::class,
                'order' => 510,
                'keywords' => 'contact',
            ]
        ];
    }

    /**
     * /api/catalog is cached for a short while (CatalogCache). Saving or
     * deleting anything it is built from makes it stale, so edits in the
     * backend and Poster syncs show up on the next request instead of after
     * the TTL.
     */
    private function flushCatalogCacheOnMenuChanges(): void
    {
        $models = [
            \OFFLINE\Mall\Models\Product::class,
            \OFFLINE\Mall\Models\Variant::class,
            \OFFLINE\Mall\Models\Category::class,
            \OFFLINE\Mall\Models\ProductPrice::class,
            \OFFLINE\Mall\Models\Price::class,
            \OFFLINE\Mall\Models\ImageSet::class,
            \OFFLINE\Mall\Models\Property::class,
            \OFFLINE\Mall\Models\PropertyValue::class,
            \Layerok\PosterPos\Models\Banner::class,
            \Layerok\PosterPos\Models\City::class,
            \Layerok\PosterPos\Models\Spot::class,
        ];

        foreach ($models as $model) {
            $model::saved(fn () => CatalogCache::flush());
            $model::deleted(fn () => CatalogCache::flush());
        }
    }
}
