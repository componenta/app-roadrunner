# Componenta App RoadRunner

`componenta/app-roadrunner` запускает существующий HTTP-конвейер Componenta
внутри воркера RoadRunner. Пакет сохраняет `Componenta\App\Scope::HTTP`,
обычные HTTP-загрузчики, конфигурацию middleware, маршрутизацию и обработку
ошибок.

Пакет отвечает только за транспорт и жизненный цикл RoadRunner. Сервисы,
хранящие данные запроса, должны очищать своё состояние через
`RequestResetterInterface`. Пакет не исследует закрытое состояние Componenta,
Cycle или PHP с помощью Reflection.

English documentation: [README.md](README.md).

## Установка

```bash
composer require componenta/app-roadrunner:^4.0
composer require --dev spiral/roadrunner-cli:^2.7
vendor/bin/rr get-binary
```

Скопируйте точку входа воркера и пример конфигурации сервера:

```bash
cp vendor/componenta/app-roadrunner/resources/bin/roadrunner.php bin/roadrunner.php
cp vendor/componenta/app-roadrunner/resources/.rr.yaml .rr.yaml
```

Composer-плагин Componenta обнаруживает
`Componenta\App\RoadRunner\ConfigProvider` из метаданных пакета. Если список
провайдеров ведётся вручную, добавьте его вместе со стандартным
`Componenta\App\Server\ConfigProvider`.

После установки или изменения конфигурации пересоберите production-кеш:

```bash
php bin/console.php app:build
```

Запустите сервер:

```bash
./rr serve -c .rr.yaml
```

## Выбор среды выполнения

Фабрики воркера принимают `Componenta\Config\ContainerValue` из `componenta/config ^4.1`. Для имени класса или интерфейса контейнер проверяет тип сервиса автоматически. Для пользовательских ID обработчиков сброса он проверяет `RequestResetterInterface`.

Провайдер настраивает сервис HTTP-приложения. Общая фабрика разрешает сервис,
зарегистрированный для области HTTP. При `RR_MODE=http` создаётся приложение
RoadRunner, в остальных случаях — обычное приложение SAPI. Создаётся только
выбранная реализация, независимо от порядка провайдеров. Регистрации CLI и
WebSocket независимы. Стандартный целевой объект загрузки HTTP всегда оборачивает
приложение и предоставляет только операции настройки middleware.

Отдельного scope RoadRunner и ручных режимов `always`/`never` нет. Запуск
RoadRunner-приложения без протокола воркера некорректен, как и запуск обычного
SAPI-приложения внутри воркера.

## Жизненный цикл запроса

RoadRunner-приложение:

1. один раз строит настроенный PSR-15-конвейер;
2. после загрузки Componenta обновляет базовое состояние `$_SERVER`;
3. получает PSR-7-запросы через официальный `PSR7Worker`;
4. обрабатывает каждый запрос тем же конвейером Componenta;
5. подготавливает и отправляет PSR-7-ответ;
6. запускает resetter-ы в порядке конфигурации;
7. закрывает буферы вывода, открытые запросом;
8. принимает следующий запрос.

Воркер использует общую регистрацию middleware из `componenta/app-http ^4.1`.
У каждого приложения свой список. При равном приоритете между запусками
сохраняется порядок регистрации, а ошибка разрешения указывает на место
вызова `App::pipe()`.

Необработанное исключение конвейера превращается в пустой ответ `500`, а
некорректные данные запроса RoadRunner — в пустой ответ `400`. Ошибка транспорта
или очистки завершает воркер с кодом `1`, чтобы RoadRunner заменил процесс с
недостоверным состоянием.

## Состояние запроса

Изменяемые общие сервисы регистрируют собственные resetter-ы. В DI 5 нет
провайдера текущего пользователя; контекст пользователя и его очистка принадлежат
приложению:

```php
use App\Tenant\TenantContext;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;

final readonly class TenantContextResetter implements RequestResetterInterface
{
    public function __construct(private TenantContext $context) {}

    public function reset(): void
    {
        $this->context->clear();
    }
}
```

```php
return [
    'roadrunner' => [
        'resetters' => [
            App\Infrastructure\Reset\TenantContextResetter::class,
        ],
    ],
];
```

Все resetter-ы вызываются, даже если один из них завершился с ошибкой. Ошибки
объединяются в `ResetFailedException`, после чего воркер завершается.

## Конфигурация

```php
return [
    'roadrunner' => [
        'http' => ['chunk_size' => 0],
        'worker' => ['intercept_side_effects' => true],
        'resetters' => [],
    ],
];
```

- `roadrunner.http.chunk_size` управляет потоковой отправкой PSR-7-ответа.
- `roadrunner.worker.intercept_side_effects` защищает протокол Goridge от
  случайного вывода PHP в stdout.
- `roadrunner.resetters` содержит упорядоченный список идентификаторов сервисов,
  реализующих `RequestResetterInterface`.
