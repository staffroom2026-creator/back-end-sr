<?php

class PushSubscription
{
    private $db;

    public function __construct()
    {
        $this->db = new Database();
    }

    public function save($userId, $endpoint, $p256dh, $auth)
    {
        $endpointHash = hash('sha256', $endpoint);
        $this->db->query("INSERT INTO push_subscriptions
                (endpoint_hash, user_id, endpoint, p256dh, auth)
            VALUES
                (:endpoint_hash, :user_id, :endpoint, :p256dh, :auth)
            ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                endpoint = VALUES(endpoint),
                p256dh = VALUES(p256dh),
                auth = VALUES(auth),
                updated_at = CURRENT_TIMESTAMP");
        $this->db->bind(':endpoint_hash', $endpointHash);
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':endpoint', $endpoint);
        $this->db->bind(':p256dh', $p256dh);
        $this->db->bind(':auth', $auth);
        return $this->db->execute();
    }

    public function getByUser($userId)
    {
        $this->db->query("SELECT endpoint_hash, endpoint, p256dh, auth
                          FROM push_subscriptions
                          WHERE user_id = :user_id");
        $this->db->bind(':user_id', $userId);
        return $this->db->resultSet();
    }

    public function deleteByEndpoint($endpoint, $userId)
    {
        $this->db->query("DELETE FROM push_subscriptions
                          WHERE endpoint_hash = :endpoint_hash AND user_id = :user_id");
        $this->db->bind(':endpoint_hash', hash('sha256', $endpoint));
        $this->db->bind(':user_id', $userId);
        $this->db->execute();
        return $this->db->rowCount() > 0;
    }

    public function deleteByHash($endpointHash, $userId)
    {
        $this->db->query("DELETE FROM push_subscriptions
                          WHERE endpoint_hash = :endpoint_hash AND user_id = :user_id");
        $this->db->bind(':endpoint_hash', $endpointHash);
        $this->db->bind(':user_id', $userId);
        return $this->db->execute();
    }
}
?>
