<?php

namespace App\Modules\Suppliers\PriceList\Source;

/**
 * P-487: WHY the price list did not arrive. The legacy threw fourteen different sentences and nothing
 * above could tell them apart - the card asks for the opposite: every failure names its own cause, so
 * the next person does not start the investigation from nothing.
 *
 * Two of these are deliberately NOT one: a login that did not pass ({@see self::LoginRefused}) and a
 * file that is not there ({@see self::NoFile}). The legacy's own note says so, and the card repeats it.
 *
 * None of the sentences carries a url, a login or a password: the whole point of P-487 is that a
 * credential never reaches a message, a log or a report (CLAUDE.md).
 */
enum FetchReason: string
{
    case NoSource = 'no_source';
    case NotHttp = 'not_http';
    case NoFile = 'no_file';
    case EmptyFolder = 'empty_folder';
    case BadExtension = 'bad_extension';
    case NoSavedUpload = 'no_saved_upload';
    case UploadFailed = 'upload_failed';
    case NoLoginUrl = 'no_login_url';
    // P-514: the seventeenth, and the card that added it says why. The legacy's five profiles moved
    // in WITHOUT their credentials - deliberately, because carrying them would mean reading live
    // third-party passwords in the clear and re-encrypting them, which is a person's job in a form
    // and not a command's. Such a profile must refuse by NAME. «Login refused» would be a lie:
    // nobody refused anything, we had nothing to log in with.
    case NoCredentials = 'no_credentials';
    case LoginRefused = 'login_refused';
    case Transport = 'transport';
    case HttpStatus = 'http_status';
    case EmptyResponse = 'empty_response';
    case NotASpreadsheet = 'not_a_spreadsheet';
    case NoLinkOnPage = 'no_link_on_page';
    case TooBig = 'too_big';
    case CannotSave = 'cannot_save';

    public function sentence(): string
    {
        return match ($this) {
            self::NoSource => 'Для цього постачальника не вказано джерело: ні теки, ні посилання.',
            self::NotHttp => 'Посилання має починатися з http:// або https://',
            self::NoFile => 'Файл не знайдено або немає прав на читання.',
            self::EmptyFolder => 'У теці немає файлів прайсу (.xlsx, .xls, .yml).',
            self::BadExtension => 'Підтримується лише .xlsx, .xls або .yml.',
            self::NoSavedUpload => 'Не отримано файл залишків і немає збереженого. Виберіть .xlsx, .xls або .yml.',
            self::UploadFailed => 'Завантаження файлу не вдалося.',
            self::NoLoginUrl => 'Не вказано адресу форми входу постачальника.',
            self::NoCredentials => 'У профілі немає облікових даних для входу до постачальника. Їх вводять на екрані «Постачальники», у профілі.',
            self::LoginRefused => 'Вхід не пройшов: постачальник відповів сторінкою входу, а не файлом.',
            self::Transport => 'Не вдалося звернутися до сервера постачальника.',
            self::HttpStatus => 'Сервер постачальника відповів кодом помилки.',
            self::EmptyResponse => 'Постачальник повернув порожню відповідь.',
            self::NotASpreadsheet => 'За посиланням прийшов не файл залишків (.xlsx/.xls/.yml).',
            self::NoLinkOnPage => 'На сторінці не знайдено посилання на файл (.xls/.xlsx/.yml). Перевірте авторизацію або задайте шаблон посилання в профілі.',
            self::TooBig => 'Файл завеликий.',
            self::CannotSave => 'Не вдалося зберегти завантажений файл.',
        };
    }

    /**
     * P-680: the sentence in the panel's language. {@see self::sentence()} stays Ukrainian on purpose: a failed run
     * writes it into its own row (`ApplyRun`), and a stored sentence must not depend on who pressed the button.
     */
    public function translated(): string
    {
        return __($this->sentence());
    }
}
