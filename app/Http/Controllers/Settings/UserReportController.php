<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\UserReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserReportController extends Controller
{
    private const STATUSES = ['pending' => '未対応', 'resolved' => '対応済み', 'dismissed' => '却下'];

    private const SOURCES = ['profile' => 'プロフィール', 'chat' => 'チャットの発言', 'boss' => 'ボス討伐チャットの発言'];

    private const USERS = ['reporter:id,name,text_id', 'reportedUser:id,name,text_id'];

    public function index(Request $request): View
    {
        $filter = $this->filter($request);
        // 個人宛の本文や管理メモは詳細を開いたときだけ取得する。
        $reports = UserReport::query()
            ->select(['id', 'created_at', 'reporter_id', 'reported_user_id', 'source', 'reason', 'status'])
            ->with(self::USERS)
            ->when($filter !== 'all', fn ($query) => $query->where('status', $filter))
            ->orderByDesc('id')->paginate(25)->appends(['filter' => $filter]);

        return view('settings.reports.index', [
            'reports' => $reports, 'filter' => $filter, 'statuses' => self::STATUSES,
            'sources' => self::SOURCES, 'reasons' => UserReport::REASONS,
        ]);
    }

    public function show(Request $request, int $report): View
    {
        // 画像の通報を確認できるようにする。対象者の現行画像は詳細の参照時だけ取得する。
        // 自己紹介も現在の公開内容を参照し、通報には複製しない。
        $record = UserReport::query()->with(['reporter:id,name,text_id', 'reportedUser:id,name,text_id,avatar,bio'])->findOrFail($report);

        return view('settings.reports.show', [
            'report' => $record, 'version' => $this->version($record),
            'context' => $this->listContext($request),
            'statuses' => self::STATUSES, 'sources' => self::SOURCES, 'reasons' => UserReport::REASONS,
        ]);
    }

    public function update(Request $request, int $report): RedirectResponse
    {
        $input = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'status' => ['required', 'string', Rule::in(array_keys(self::STATUSES))],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ], [
            'version.*' => '通報の詳細を開き直してください。',
            'status.*' => '対応状況を選んでください。',
            'admin_note.*' => '管理メモは2,000文字以内で入力してください。',
        ]);

        $saved = DB::transaction(function () use ($report, $input): bool {
            // 複数の画面で確認していても、別の担当者が先に保存した判断やメモを上書きしない。
            $record = UserReport::query()->lockForUpdate()->findOrFail($report);
            if ($this->version($record) !== $input['version']) {
                return false;
            }

            // 対応の記録だけを変更する。チャット禁止は対象者を確認した上で別途設定する。
            if ($record->status !== $input['status']) {
                $record->status = $input['status'];
                $record->reviewed_at = $record->status === 'pending' ? null : now();
            }
            if (array_key_exists('admin_note', $input)) {
                $record->admin_note = $input['admin_note'];
            }
            $record->save();

            return true;
        });

        $detail = redirect()->route('settings.reports.show', ['report' => $report] + $this->listContext($request));

        return $saved
            ? $detail->with('status', '対応状況と管理メモを保存しました。')
            : $detail->withErrors(['version' => '別の画面で更新されたため保存しませんでした。最新の内容を確認してください。']);
    }

    private function filter(Request $request): string
    {
        $filter = $request->query('filter');

        return in_array($filter, [...array_keys(self::STATUSES), 'all'], true) ? $filter : 'pending';
    }

    /** 一覧に戻る際は絞り込みとページ番号のみ引き継ぐ。 */
    private function listContext(Request $request): array
    {
        return ['filter' => $this->filter($request), 'page' => max(1, $request->integer('page'))];
    }

    private function version(UserReport $report): string
    {
        // 同じ秒に受け付けた別の通報や、同じ秒に保存された状態・メモの違いも検出する。
        return hash('sha256', serialize([$report->id, $report->status, $report->admin_note, $report->getRawOriginal('updated_at')]));
    }
}
