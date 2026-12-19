<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

use App\Models\Traits\FixesSqlServerDates;

class DocumentVersion extends Model
{
    use HasFactory, FixesSqlServerDates;

    public const OLE_PREVIEW_NOTICE = 'Objek lama dengan gambar pratinjau diubah menjadi gambar biasa. Berkas asli disimpan. Periksa kembali posisi dan isi gambar sebelum mengajukan.';

    protected $fillable = [
        'document_id', 'versi', 'file_path', 'file_pdf_path',
        'file_name', 'file_size', 'uploaded_by', 'catatan', 'is_current',
    ];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'uploaded_by' => 'integer',
            'is_current' => 'boolean',
            'versi' => 'integer',
        ];
    }

    public function getCatatanAttribute(?string $value): ?string
    {
        // Older drafts may contain the automatically appended normalization notice.
        if ($value !== null && str_ends_with($value, self::OLE_PREVIEW_NOTICE)) {
            $note = trim(substr($value, 0, -strlen(self::OLE_PREVIEW_NOTICE)));

            return $note === '' ? null : $note;
        }

        return $value;
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifications()
    {
        return $this->hasMany(DocumentVerification::class);
    }

    public function signatureOtpChallenges()
    {
        return $this->hasMany(SignatureOtpChallenge::class);
    }

    public function getFileSizeHumanAttribute(): string
    {
        $bytes = $this->file_size ?? 0;
        if ($bytes >= 1048576) return round($bytes / 1048576, 2) . ' MB';
        if ($bytes >= 1024)    return round($bytes / 1024, 2) . ' KB';
        return $bytes . ' B';
    }
}
