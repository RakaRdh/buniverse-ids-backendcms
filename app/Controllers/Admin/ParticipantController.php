<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseAdminController;
use App\Models\ParticipantModel;

class ParticipantController extends BaseAdminController
{
    public function index()
    {
        $eventId = $this->activeEvent['id'] ?? null;
        if (!$eventId) {
            return redirect()->to(base_url('admin/events'))->with('error', 'Please select an event first.');
        }

        $participantModel = new ParticipantModel();
        
        $filterStatus = $this->request->getGet('status');
        $filterCheckedIn = $this->request->getGet('is_checked_in');
        $search = trim((string)$this->request->getGet('search'));

        $builder = $participantModel->where('event_id', $eventId);

        if (!empty($filterStatus)) {
            $builder->where('status', $filterStatus);
        }

        if ($filterCheckedIn !== null && $filterCheckedIn !== '') {
            $builder->where('is_checked_in', (int)$filterCheckedIn);
        }

        if (!empty($search)) {
            $builder->groupStart()
                ->like('full_name', $search)
                ->orLike('email', $search)
                ->orLike('phone', $search)
                ->orLike('company_name', $search)
                ->orLike('company_email', $search)
                ->orLike('ticket_code', $search)
            ->groupEnd();
        }

        $todayDate = date('Y-m-d');
        $builder->select("participants.*, (SELECT COUNT(*) FROM participant_checkins WHERE participant_checkins.participant_id = participants.id) as checkin_count, (SELECT COUNT(*) FROM participant_checkins WHERE participant_checkins.participant_id = participants.id AND participant_checkins.checkin_date = '{$todayDate}') as checked_in_today");
        $participants = $builder->orderBy('id', 'DESC')->findAll();

        // Summary counts
        $totalRegistered = $participantModel->where('event_id', $eventId)->where('status', 'confirmed')->countAllResults();
        $totalCheckedIn  = $participantModel->where('event_id', $eventId)->where('status', 'confirmed')->where('is_checked_in', 1)->countAllResults();
        $unattended      = max(0, $totalRegistered - $totalCheckedIn);

        $failedLogData = $this->fetchFrontendFailedEmailLogs();

        $this->data['participants']    = $participants;
        $this->data['totalRegistered'] = $totalRegistered;
        $this->data['totalCheckedIn']  = $totalCheckedIn;
        $this->data['unattended']      = $unattended;
        $this->data['failedEmailLogs'] = $failedLogData['logs'] ?? [];
        $this->data['failedTicketMap'] = $failedLogData['tickets'] ?? [];
        $this->data['failedEmailMap']  = $failedLogData['emails'] ?? [];
        $this->data['filterStatus']    = $filterStatus;
        $this->data['filterCheckedIn'] = $filterCheckedIn;
        $this->data['search']          = $search;
        $this->data['pageTitle']       = 'Participant Management';
        $this->data['activeMenu']      = 'participants';

        return $this->render('admin/participants/index', $this->data);
    }

    public function checkin($id)
    {
        $participantModel = new ParticipantModel();
        $participant = $participantModel->find($id);
        if (!$participant) {
            return redirect()->back()->with('error', 'Participant not found.');
        }

        $db = \Config\Database::connect();
        $action = trim((string)$this->request->getPost('action')); // 'cancel' | 'mark_day_2' | ''
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $adminId = $this->currentAdmin['id'] ?? null;

        $existingLogs = $db->table('participant_checkins')
            ->where('participant_id', $id)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $checkinCount = count($existingLogs);
        $visitDay = $participant['visit_day'] ?? 'all_days';
        $isCurrentlyChecked = ((int)$participant['is_checked_in'] === 1) || $checkinCount > 0;

        if ($action === 'cancel' || ($isCurrentlyChecked && $action !== 'mark_day_2' && !($visitDay === 'all_days' && $checkinCount <= 1))) {
            $participantModel->update($id, [
                'is_checked_in' => 0,
                'checked_in_at' => null,
                'checked_in_by' => null,
            ]);
            $db->table('participant_checkins')->where('participant_id', $id)->delete();
            return redirect()->back()->with('success', 'Check-in status removed.');
        }

        $effectiveDate = $today;
        if ($visitDay === 'all_days' && $checkinCount === 1 && $existingLogs[0]['checkin_date'] === $today) {
            $effectiveDate = date('Y-m-d', strtotime('+1 day', strtotime($today)));
        }

        $participantModel->update($id, [
            'is_checked_in' => 1,
            'checked_in_at' => $now,
            'checked_in_by' => $adminId,
        ]);

        $hasDate = $db->table('participant_checkins')
            ->where('participant_id', $id)
            ->where('checkin_date', $effectiveDate)
            ->countAllResults();
        if ($hasDate === 0) {
            $dayNum = $checkinCount + 1;
            $db->table('participant_checkins')->insert([
                'participant_id'  => $id,
                'event_id'        => $participant['event_id'] ?? null,
                'checkin_date'    => $effectiveDate,
                'checkin_time'    => $now,
                'gate_officer_id' => $adminId,
                'note'            => "Marked as Checked-In (Day {$dayNum}) from CMS",
                'created_at'      => $now,
            ]);
        }

        $statusMsg = ($visitDay === 'all_days' && $checkinCount === 1)
            ? 'Participant marked as Visited (Day 2).'
            : 'Participant marked as visited/checked-in.';
        return redirect()->back()->with('success', $statusMsg);
    }

    protected function getInternalApiToken(): string
    {
        return (string)(env('INTERNAL_API_KEY') ?: 'emf2026-cms-resend-email');
    }

    protected function getFrontendEmfUrls(string $path): array
    {
        $path = '/' . ltrim($path, '/');
        $candidateUrls = [];

        $configuredUrl = trim((string)env('FRONTEND_EMF_URL'));
        if ($configuredUrl !== '') {
            $candidateUrls[] = rtrim($configuredUrl, '/') . $path;
        }

        if (ENVIRONMENT !== 'development') {
            $candidateUrls[] = 'https://investor.id/energi-mineral-festival-2026' . $path;
            $cmsRoot = preg_replace('#/backend/?$#i', '', rtrim(base_url(), '/'));
            $candidateUrls[] = $cmsRoot . '/energi-mineral-festival-2026' . $path;
            $candidateUrls[] = 'https://investordailysummit.com/energi-mineral-festival-2026' . $path;
        } else {
            $candidateUrls[] = 'http://localhost:8080' . $path;
            $candidateUrls[] = 'http://127.0.0.1:8080' . $path;
        }

        return array_values(array_unique($candidateUrls));
    }

    protected function fetchFrontendFailedEmailLogs(): array
    {
        $token = $this->getInternalApiToken();
        foreach ($this->getFrontendEmfUrls('/api/email-logs') as $url) {
            try {
                $client = \Config\Services::curlrequest([
                    'timeout'     => 2.0,
                    'http_errors' => false,
                    'verify'      => false,
                ]);
                $resp = $client->get($url, [
                    'headers' => [
                        'Accept'           => 'application/json',
                        'X-Internal-Token' => $token,
                    ],
                ]);
                if ($resp->getStatusCode() === 200) {
                    $body = json_decode((string)$resp->getBody(), true);
                    if (is_array($body) && !empty($body['success'])) {
                        return [
                            'logs'    => is_array($body['logs'] ?? null) ? $body['logs'] : [],
                            'tickets' => is_array($body['tickets'] ?? null) ? $body['tickets'] : [],
                            'emails'  => is_array($body['emails'] ?? null) ? $body['emails'] : [],
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // Fallback ke URL berikutnya
            }
        }
        return ['logs' => [], 'tickets' => [], 'emails' => []];
    }

    public function resendEmail($id)
    {
        $participantModel = new ParticipantModel();
        $participant = $participantModel->find($id);
        if (!$participant) {
            return redirect()->back()->with('error', 'Participant not found.');
        }

        if (empty($participant['email'])) {
            return redirect()->back()->with('error', 'Participant has no email address.');
        }

        $token = $this->getInternalApiToken();
        $candidateUrls = $this->getFrontendEmfUrls('/api/resend-ticket-email');

        $lastError = 'Gagal menghubungi FrontendEMF untuk resend email.';
        foreach ($candidateUrls as $url) {
            try {
                $client = \Config\Services::curlrequest([
                    'timeout'     => 35,
                    'http_errors' => false,
                    'verify'      => false,
                ]);
                $resp = $client->post($url, [
                    'headers' => [
                        'Accept'           => 'application/json',
                        'X-Internal-Token' => $token,
                    ],
                    'json' => [
                        'participant_id' => (int)$id,
                    ],
                ]);

                $status = $resp->getStatusCode();
                $body = json_decode((string)$resp->getBody(), true);
                if (is_array($body) && array_key_exists('success', $body)) {
                    if ($status >= 200 && $status < 300 && !empty($body['success'])) {
                        return redirect()->back()->with('success', $body['message'] ?? ('Email e-ticket berhasil dikirim ulang ke ' . $participant['email']));
                    }
                    return redirect()->back()->with('error', $body['message'] ?? 'Gagal mengirim ulang email.');
                }
                $lastError = "HTTP {$status} dari {$url}";
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return redirect()->back()->with('error', 'Resend email gagal: ' . $lastError);
    }

    public function delete($id)
    {
        // Only superadmin and editor can delete
        if ($this->currentAdmin['role'] === 'receptionist') {
            return redirect()->back()->with('error', 'Unauthorized.');
        }

        $participantModel = new ParticipantModel();
        $participantModel->delete($id);
        return redirect()->back()->with('success', 'Participant record deleted.');
    }

    public function export()
    {
        $eventId = $this->activeEvent['id'] ?? null;
        if (!$eventId) {
            return redirect()->to(base_url('admin/events'))->with('error', 'Please select an event first.');
        }

        $participantModel = new ParticipantModel();
        $participants = $participantModel->where('event_id', $eventId)->orderBy('id', 'ASC')->findAll();

        $filename = 'participants_' . ($this->activeEvent['slug'] ?? 'event') . '_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $output = fopen('php://output', 'w');
        // BOM for Excel UTF-8
        fputs($output, "\xEF\xBB\xBF");

        fputcsv($output, [
            'ID',
            'Ticket Code',
            'Full Name',
            'Email',
            'Phone',
            'Address',
            'Job Title',
            'Company / Instansi',
            'Company Email',
            'PIC Name',
            'PIC Email',
            'PIC Phone',
            'Source Info',
            'Status',
            'Visited / Checked In',
            'Checked In At',
            'Registered At',
        ]);

        foreach ($participants as $p) {
            fputcsv($output, [
                $p['id'],
                $p['ticket_code'],
                $p['full_name'],
                $p['email'],
                $p['phone'],
                $p['address'],
                $p['job_title'],
                $p['company_name'],
                $p['company_email'] ?? '',
                $p['pic_name'],
                $p['pic_email'],
                $p['pic_phone'],
                $p['source_info'],
                $p['status'],
                $p['is_checked_in'] ? 'YES' : 'NO',
                $p['checked_in_at'],
                $p['created_at'],
            ]);
        }

        fclose($output);
        exit;
    }
}
