<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use App\Mail\ApplicationSubmitted;
use App\Mail\ApplicationThankYou;
use App\Models\ContactSetting;

class ApplicationController extends Controller
{
    public function show()
    {
        return view('application');
    }

    public function store(Request $request)
    {
        \Log::info('APPLICATION FORM SUBMISSION STARTED', [
            'ip' => $request->ip(),
            'timestamp' => now(),
            'all_data' => $request->except(['resume', 'agree_terms'])
        ]);

        // Input validation and sanitization
        $validator = Validator::make($request->all(), [
            // Personal Information
            'first_name' => 'required|string|max:50|regex:/^[a-zA-Z\s\-\'\.]+$/',
            'last_name' => 'required|string|max:50|regex:/^[a-zA-Z\s\-\'\.]+$/',
            'address' => 'nullable|string|max:200',
            'city' => 'nullable|string|max:100|regex:/^[a-zA-Z\s\-\'\.]+$/',
            'gender' => 'required|in:male,female,other,prefer_not_to_say',
            'date_of_birth' => 'required|date|before:today|after:1950-01-01',

            // License & Qualifications
            'security_license' => 'required|string|max:50|regex:/^[A-Z0-9\-]+$/',
            'license_expiry' => 'required|date|after:today',
            'has_vehicle' => 'required|in:yes,no',
            'certifications' => 'nullable|array',
            'certifications.*' => 'string|in:first_aid,use_of_force,baton,emergency_response',

            // Work Preference & Wages
            'work_preference' => 'required|array|min:1',
            'work_preference.*' => 'string|in:Any time,Part time,Full time,Nights only,Days only',
            'expected_wages' => 'required|string|max:100',

            // Work History and Training
            'work_history' => 'required|string|max:2000',

            // Contact Information
            'email' => 'required|email|max:255',
            'phone' => 'required|string|max:30|regex:/^[\+]?[1]?\s?[\(]?[0-9]{3}[\)]?\s?[-\s\.]?[0-9]{3}[-\s\.]?[0-9]{4}$/',
            'best_time_to_contact' => 'nullable|string|max:200',

            // Background Information
            'criminal_record' => 'required|in:yes,no',

            // File Upload
            'resume' => 'required|file|mimes:pdf,docx,doc|max:10240', // 10MB max

            // Agreement
            'agree_terms' => 'required|accepted',
        ], [
            'first_name.regex' => 'First name contains invalid characters.',
            'last_name.regex' => 'Last name contains invalid characters.',
            'city.regex' => 'City name contains invalid characters.',
            'security_license.regex' => 'Security license format is invalid.',
            'phone.regex' => 'Please enter a valid 10-digit phone number.',
            'email.email' => 'Please enter a valid email address.',
            'date_of_birth.before' => 'Date of birth must be in the past.',
            'date_of_birth.after' => 'Please enter a valid date of birth.',
            'license_expiry.after' => 'License must not be expired.',
            'work_preference.min' => 'Please select at least one work preference.',
            'expected_wages.required' => 'Please enter your expected wages.',
            'expected_wages.string' => 'Expected wages must be text (e.g., $18.20/hour, Negotiable).',
            'expected_wages.max' => 'Expected wages cannot exceed 100 characters.',
            'resume.required' => 'Please attach your resume (PDF or Word document).',
            'resume.mimes' => 'Invalid file type. Only PDF or Word documents are accepted (.pdf, .docx, .doc)',
            'resume.max' => 'Resume file size cannot exceed 10MB.',
            'resume.file' => 'Resume must be a valid file.',
        ]);

        if ($validator->fails()) {
            \Log::warning('APPLICATION FORM VALIDATION FAILED', [
                'ip' => $request->ip(),
                'errors' => $validator->errors()->toArray(),
                'failed_fields' => array_keys($validator->errors()->toArray())
            ]);

            return back()
                ->withErrors($validator)
                ->withInput($request->except(['resume']))
                ->with('validation_failed', 'Please correct the errors below and try again.');
        }

        try {
            // Sanitize input data
            $sanitizedData = $this->sanitizeInput($validator->validated());

            // Handle file upload securely
            $resumePath = null;
            $resumeUrl = null;
            $resumeFilename = null;
            if ($request->hasFile('resume')) {
                $uploadResult = $this->handleFileUpload($request->file('resume'));
                $resumePath = $uploadResult['path'];
                $resumeUrl = $uploadResult['url'];
                $resumeFilename = $uploadResult['filename'];
            }

            // Store application data (you can save to database here)
            $applicationData = array_merge($sanitizedData, [
                'resume_path' => $resumePath,
                'resume_url' => $resumeUrl,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'submitted_at' => now(),
            ]);

            // For now, just log the application (replace with database storage)
            \Log::info('New job application submitted', $applicationData);

            // Send email notifications (if enabled)
            if (env('ENABLE_EMAIL_NOTIFICATIONS', true)) {
                try {
                    $applicantEmail = $sanitizedData['email'];
                    $mailDriver = env('MAIL_MAILER', 'log');

                    // Get contact settings from database
                    $contactSettings = ContactSetting::first();
                    $adminEmail = $contactSettings?->application_recipient_email
                        ?: env('ADMIN_EMAIL', 'survailpro@rogers.com');
                    $contactPhone = $contactSettings->main_phone_number ?? '519-770-6634';
                    $contactEmail = $contactSettings->email ?? 'survailpro@rogers.com';

                    \Log::info('Sending application notification emails', [
                        'driver' => $mailDriver,
                        'admin_email' => $adminEmail,
                        'applicant_email' => $applicantEmail,
                        'applicant' => $applicationData['first_name'] . ' ' . $applicationData['last_name']
                    ]);

                    // Send structured email to HR with resume attachment
                    Mail::to($adminEmail)->send(new ApplicationSubmitted($applicationData, $resumePath, $contactPhone, $contactEmail));

                    // Send thank you email to applicant
                    Mail::to($applicantEmail)->send(new ApplicationThankYou(
                        $applicationData['first_name'],
                        $applicationData['last_name'],
                        $contactPhone,
                        $contactEmail
                    ));

                    if ($mailDriver === 'log') {
                        \Log::info('Application notifications logged (using log driver)', [
                            'hr_email' => $adminEmail,
                            'applicant_email' => $applicantEmail
                        ]);
                    } else {
                        \Log::info('Application notification emails sent successfully', [
                            'hr_email' => $adminEmail,
                            'applicant_email' => $applicantEmail,
                            'driver' => $mailDriver
                        ]);
                    }
                } catch (\Exception $emailError) {
                    \Log::error('Failed to send application notification emails: ' . $emailError->getMessage(), [
                        'driver' => env('MAIL_MAILER', 'log'),
                        'admin_email' => env('ADMIN_EMAIL', 'survailpro@rogers.com'),
                        'error_trace' => $emailError->getTraceAsString(),
                        'error_file' => $emailError->getFile(),
                        'error_line' => $emailError->getLine()
                    ]);
                    // Don't fail the application submission if email fails
                    // But log it prominently
                    \Log::critical('APPLICATION SUBMITTED BUT EMAILS FAILED TO SEND', [
                        'applicant' => $applicationData['first_name'] . ' ' . $applicationData['last_name'],
                        'applicant_email' => $applicationData['email']
                    ]);
                }
            } else {
                \Log::info('Email notifications disabled - skipping email notification');
            }

            // Send success response
            \Log::info('APPLICATION SUBMISSION COMPLETED SUCCESSFULLY', [
                'applicant' => $applicationData['first_name'] . ' ' . $applicationData['last_name'],
                'email' => $applicationData['email'],
                'redirect_to' => 'application'
            ]);

            return redirect()->route('application')->with('success',
                'Your application has been submitted successfully! We will review your application and contact you if you are selected for further consideration.');

        } catch (\Throwable $e) {
            \Log::error('Application submission error: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'had_resume' => $request->hasFile('resume'),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()
                ->withErrors(['submission' => 'There was an error processing your application. Please try again.'])
                ->withInput($request->except(['resume']));
        }
    }

    private function sanitizeInput(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $sanitized[$key] = array_map(function($item) {
                    return htmlspecialchars(strip_tags(trim($item)), ENT_QUOTES, 'UTF-8');
                }, $value);
            } elseif (is_string($value)) {
                // Remove potential XSS vectors
                $sanitized[$key] = htmlspecialchars(strip_tags(trim($value)), ENT_QUOTES, 'UTF-8');
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function handleFileUpload($file): array
    {
        // Generate secure filename
        $originalName = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());

        // Validate extension - ONLY allow PDF and Word documents
        $allowedExtensions = ['pdf', 'docx', 'doc'];
        if (!in_array($extension, $allowedExtensions)) {
            \Log::warning('Invalid file extension attempted', [
                'filename' => $originalName,
                'extension' => $extension
            ]);
            throw new \Exception('Invalid file type. Only PDF or Word documents (.pdf, .docx, .doc) are allowed.');
        }

        $filename = Str::random(40) . '.' . $extension;

        // Additional security checks - MIME type validation
        $realMimeType = $file->getMimeType();
        $allowedMimes = [
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/msword'
        ];

        if (!in_array($realMimeType, $allowedMimes)) {
            \Log::warning('Invalid MIME type attempted', [
                'filename' => $originalName,
                'mime_type' => $realMimeType
            ]);
            throw new \Exception('Invalid file type. Only PDF or Word documents are allowed.');
        }

        // Verify the file really is a PDF or Word document by its signature.
        // (Scanning the raw bytes for strings like '<%' rejects almost every real
        // PDF, since compressed streams contain those byte pairs by chance.)
        $handle = fopen($file->getRealPath(), 'rb');
        $magic = $handle ? fread($handle, 8) : '';
        if ($handle) {
            fclose($handle);
        }

        $signatureMatches = match ($extension) {
            'pdf' => str_starts_with($magic, '%PDF-'),
            // .docx is a ZIP container; .doc is an OLE2 compound file
            'docx' => str_starts_with($magic, "PK\x03\x04"),
            'doc' => str_starts_with($magic, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")
                || str_starts_with($magic, "PK\x03\x04"),
            default => false,
        };

        if (!$signatureMatches) {
            \Log::warning('File signature did not match extension', [
                'filename' => $originalName,
                'extension' => $extension,
                'magic' => bin2hex($magic),
            ]);
            throw new \Exception('That file does not appear to be a valid PDF or Word document. Please re-save it and try again.');
        }

        // Store file DIRECTLY in public/resumes directory (no symlink needed)
        $publicPath = 'resumes/' . $filename;
        $fullPath = public_path($publicPath);

        // Ensure directory exists
        $resumesDir = public_path('resumes');
        if (!is_dir($resumesDir)) {
            mkdir($resumesDir, 0755, true);
        }

        // Move file to public directory
        $file->move($resumesDir, $filename);

        // Generate public URL (direct access, no symlink needed)
        $url = asset($publicPath);

        // Log file upload
        \Log::info('Resume uploaded', [
            'original_name' => $originalName,
            'stored_name' => $filename,
            'stored_path' => $publicPath,
            'full_path' => $fullPath,
            'public_url' => $url,
            'file_exists' => file_exists($fullPath),
            'size' => filesize($fullPath),
            'mime_type' => $realMimeType,
            'extension' => $extension
        ]);

        return [
            'path' => $publicPath,
            'url' => $url,
            'filename' => $filename
        ];
    }

}
