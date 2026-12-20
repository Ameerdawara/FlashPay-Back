<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * رسائل أخطاء موحّدة وواضحة (JSON) لكل مسارات الـ API.
 * الشكل دائماً: { status:'error', message:'...', errors?:{...} }
 * استخدم  throw new \DomainException('رسالة للمستخدم')  للأخطاء المنطقية المقصودة (422).
 */
class ApiErrors
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $r, Throwable $e) => $r->is('api/*') || $r->expectsJson()
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (!($request->is('api/*') || $request->expectsJson())) {
                return null; // صفحات الويب العادية كما هي
            }

            [$status, $message, $extra] = self::map($e);

            $body = ['status' => 'error', 'message' => $message] + $extra;

            if (config('app.debug') && $status >= 500) {
                $body['debug'] = [
                    'exception' => get_class($e),
                    'message'   => $e->getMessage(),
                    'file'      => $e->getFile() . ':' . $e->getLine(),
                ];
            }

            return response()->json($body, $status);
        });
    }

    private static function map(Throwable $e): array
    {
        if ($e instanceof ValidationException) {
            $errors = $e->errors();
            return [422, (string) collect($errors)->flatten()->first() ?: 'البيانات المدخلة غير صحيحة', ['errors' => $errors]];
        }

        if ($e instanceof \DomainException) {
            return [422, $e->getMessage(), []];
        }

        if ($e instanceof AuthenticationException) {
            return [401, 'انتهت الجلسة أو لم تسجّل الدخول، يرجى تسجيل الدخول من جديد', []];
        }

        if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
            return [403, 'ليس لديك صلاحية لتنفيذ هذه العملية', []];
        }

        if ($e instanceof ModelNotFoundException) {
            $names = [
                'Transfer' => 'الحوالة', 'User' => 'المستخدم', 'Office' => 'المكتب',
                'Currency' => 'العملة', 'BankTransfer' => 'الحوالة البنكية',
                'ProfitSafe' => 'صندوق الأرباح', 'OfficeSafe' => 'خزنة المكتب',
            ];
            $name = $names[class_basename($e->getModel())] ?? 'السجل المطلوب';
            return [404, "{$name} غير موجود(ة)", []];
        }

        if ($e instanceof NotFoundHttpException) {
            return [404, 'المسار المطلوب غير موجود', []];
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            return [405, 'طريقة الطلب غير مسموحة لهذا المسار', []];
        }

        if ($e instanceof ThrottleRequestsException) {
            return [429, 'محاولات كثيرة، يرجى الانتظار قليلاً ثم المحاولة مرة أخرى', []];
        }

        if ($e instanceof PostTooLargeException) {
            return [413, 'حجم الملف أو البيانات المرسلة يتجاوز الحد المسموح على السيرفر', []];
        }

        if ($e instanceof QueryException) {
            $code = $e->errorInfo[1] ?? null;
            return match (true) {
                in_array($code, [1451, 1452]) => [409, 'لا يمكن تنفيذ العملية لوجود بيانات مرتبطة بهذا السجل', []],
                $code === 1062               => [409, 'هذه القيمة مسجّلة مسبقاً (تكرار)', []],
                in_array($code, [1048, 1364]) => [500, 'حقل مطلوب في قاعدة البيانات لم يُرسل (تحقق من الـ migrations والقيم الافتراضية)', []],
                in_array($code, [1054, 1146]) => [500, 'بنية قاعدة البيانات غير محدّثة (عمود أو جدول ناقص) — شغّل php artisan migrate', []],
                $code === 1265 || $code === 1366 => [422, 'قيمة غير مقبولة لأحد الحقول (مثل حالة غير معرّفة في قاعدة البيانات)', []],
                default                      => [500, 'خطأ في قاعدة البيانات أثناء تنفيذ العملية', []],
            };
        }

        if ($e instanceof HttpExceptionInterface) {
            return [$e->getStatusCode(), $e->getMessage() ?: 'تعذّر تنفيذ الطلب', []];
        }

        return [500, 'حدث خطأ غير متوقع في السيرفر، تم تسجيله وسيتم مراجعته', []];
    }
}
