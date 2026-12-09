# Клиенты Digital Health

## Подключение

Откройте «Устройства» в веб-кабинете и создайте код. В приложении укажите HTTPS-адрес установки и 10 цифр. На Android и iPhone системная камера может открыть QR в установленном приложении. Код действует пять минут и используется один раз. Отозвать подключение можно из кабинета.

## Windows

Сборка из `clients/windows` на .NET 10.

```powershell
dotnet publish DigitalHealth.csproj -c Release -r win-x64 --self-contained true -p:PublishSingleFile=true
```

Откройте DigitalHealth.exe и подключите установку. В меню иконки доступны сводка, ручное обновление, открытие кабинета, автозапуск и отзыв доступа.

## Android

Проект открывается в Android Studio. Для сборки подходят JDK 17, Android SDK 35 и Gradle 8.11.1.

```text
gradle -p clients/android assembleDebug
```

Подписанный отладочный APK подходит для теста. Для регулярного распространения подпишите релиз своим Android-ключом. После установки добавьте виджет Digital Health с домашнего экрана. Фоновый виджет показывает время последнего успешного обновления.

Для FCM настройте приложение Firebase с идентификатором `ru.caid.digitalhealth`. В конфиге установки задайте закрытый массив `fcm` с `client_email`, `private_key`, `project_id` и публичный массив `firebase_client` с `app_id`, `api_key`, `project_id`, `sender_id`. Включите Firebase Cloud Messaging API. После входа нажмите «Включить Push».

## iPhone

На macOS установите Xcode и XcodeGen, затем выполните `xcodegen generate` в `clients/ios`. В Xcode выберите команду разработчика для приложения и виджета. Настройте App Group `group.ru.caid.digitalhealth` и включите Push Notifications. Установка через TestFlight требует Apple Developer Program, подписи и сборки, загруженной в App Store Connect.

В закрытом конфиге установки укажите массив `apns` с `key_id`, `team_id`, `private_key` в формате PEM, `bundle_id` и переключателем `sandbox`. Для TestFlight укажите `sandbox => false`. После установки подключите iPhone в кабинете, включите уведомления и добавьте виджет.
