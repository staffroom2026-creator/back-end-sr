<?php

class TeacherProfileDocument
{
    private $db;

    public function __construct()
    {
        $this->db = new Database();
    }

    public function getByUser($userId)
    {
        $this->db->query("SELECT document_id, user_id, category, record_id, name, file_url, mime_type, file_size, created_at, updated_at
                          FROM teacher_profile_documents
                          WHERE user_id = :user_id
                          ORDER BY created_at DESC");
        $this->db->bind(':user_id', $userId);
        return $this->db->resultSet();
    }

    public function getByIdForUser($documentId, $userId)
    {
        $this->db->query("SELECT document_id, user_id, category, record_id, name, file_url, mime_type, file_size
                          FROM teacher_profile_documents
                          WHERE document_id = :document_id AND user_id = :user_id");
        $this->db->bind(':document_id', $documentId);
        $this->db->bind(':user_id', $userId);
        return $this->db->single();
    }

    public function create($userId, $category, $recordId, $name, $fileUrl, $mimeType, $fileSize)
    {
        $documentId = bin2hex(random_bytes(24));
        $this->db->query("INSERT INTO teacher_profile_documents
                          (document_id, user_id, category, record_id, name, file_url, mime_type, file_size)
                          VALUES (:document_id, :user_id, :category, :record_id, :name, :file_url, :mime_type, :file_size)");
        $this->db->bind(':document_id', $documentId);
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':category', $category);
        $this->db->bind(':record_id', $recordId);
        $this->db->bind(':name', mb_substr(basename($name), 0, 255));
        $this->db->bind(':file_url', $fileUrl);
        $this->db->bind(':mime_type', $mimeType);
        $this->db->bind(':file_size', $fileSize);

        if (!$this->db->execute()) return false;
        return $this->getByIdForUser($documentId, $userId);
    }

    public function delete($documentId, $userId)
    {
        $this->db->query("DELETE FROM teacher_profile_documents WHERE document_id = :document_id AND user_id = :user_id");
        $this->db->bind(':document_id', $documentId);
        $this->db->bind(':user_id', $userId);
        return $this->db->execute() && $this->db->rowCount() > 0;
    }
}
?>
