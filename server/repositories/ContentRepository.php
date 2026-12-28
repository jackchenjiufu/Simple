<?php
/**
 * 内容数据访问层
 * 处理内容相关的数据库操作
 */
require_once __DIR__ . '/../api/source_name_helper.php';

class ContentRepository {
    /**
     * 数据库连接
     * @var PDO
     */
    private $db;
    
    /**
     * 构造函数
     * @param PDO $db 数据库连接
     */
    public function __construct($db) {
        $this->db = $db;
    }
    
    /**
     * 获取轮播图数据
     * @param int $limit 限制数量
     * @return array 轮播图数据
     */
    public function getCarousels($limit = 5) {
        $query = "SELECT * FROM carousels ORDER BY order_num ASC LIMIT :limit";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * 获取内容列表
     * @param array $filters 过滤条件
     * @param int $limit 限制数量
     * @param int $offset 偏移量
     * @return array 内容列表
     */
    public function getContentList($filters = [], $limit = 10, $offset = 0) {
        // 构建查询条件（表别名 c；关联 users 取 author）
        $whereClause = [];
        $params = [':limit' => $limit, ':offset' => $offset];

        if (!empty($filters['type'])) {
            $whereClause[] = "c.type = :type";
            $params[':type'] = $filters['type'];
        }

        if (!empty($filters['user_id'])) {
            $whereClause[] = "c.user_id = :user_id";
            $params[':user_id'] = $filters['user_id'];
        }

        if (!empty($filters['category'])) {
            $whereClause[] = "c.category = :category";
            $params[':category'] = $filters['category'];
        }

        if (!empty($filters['status'])) {
            $whereClause[] = "c.status = :status";
            $params[':status'] = $filters['status'];
        }

        // sort=simple：首页两层排序（置顶 → 最新）；缺省保持旧行为 created_at DESC
        $orderBy = (isset($filters['sort']) && $filters['sort'] === 'simple')
            ? "c.is_pinned DESC, c.created_at DESC"
            : "c.created_at DESC";

        // 构建完整查询
        $query = "SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id";

        if (!empty($whereClause)) {
            $query .= " WHERE " . implode(" AND ", $whereClause);
        }

        $query .= " ORDER BY $orderBy LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, in_array($key, [':limit', ':offset'], true) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // 补展示字段：source_name / published_at / images（不删改原列）
        foreach ($rows as $i => $row) {
            $rows[$i] = contentFormatItem($row, $this->db);
        }
        return $rows;
    }
    
    /**
     * 根据ID获取内容详情
     * @param int $id 内容ID
     * @return array|null 内容详情或null
     */
    public function getContentById($id) {
        $query = "SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id WHERE c.id = :id LIMIT 0,1";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $row;
        return contentFormatItem($row, $this->db);
    }
    
    /**
     * 创建新内容
     * @param array $contentData 内容数据
     * @return int|null 创建的内容ID或null
     */
    public function createContent($contentData) {
        // 构建插入字段和值
        $fields = array_keys($contentData);
        $placeholders = array_map(function($field) {
            return ":{$field}";
        }, $fields);
        
        $query = sprintf(
            "INSERT INTO content (%s) VALUES (%s)",
            implode(", ", $fields),
            implode(", ", $placeholders)
        );
        
        $stmt = $this->db->prepare($query);
        
        foreach ($contentData as $field => $value) {
            $stmt->bindValue(":{$field}", $value);
        }
        
        if ($stmt->execute()) {
            return $this->db->lastInsertId();
        }
        
        return null;
    }
    
    /**
     * 更新内容
     * @param int $id 内容ID
     * @param array $contentData 内容数据
     * @return bool 是否更新成功
     */
    public function updateContent($id, $contentData) {
        // 构建更新字段
        $updateFields = [];
        $params = [':id' => $id];
        
        foreach ($contentData as $key => $value) {
            $updateFields[] = "{$key}=:{$key}";
            $params[":{$key}"] = $value;
        }
        
        if (empty($updateFields)) {
            return false;
        }
        
        $query = "UPDATE content SET " . implode(", ", $updateFields) . " WHERE id = :id";
        $stmt = $this->db->prepare($query);
        
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        
        return $stmt->execute();
    }
    
    /**
     * 删除内容
     * @param int $id 内容ID
     * @return bool 是否删除成功
     */
    public function deleteContent($id) {
        $query = "DELETE FROM content WHERE id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
    
    /**
     * 获取内容总数（支持筛选条件）
     * @param array $filters 过滤条件
     * @return int 内容总数
     */
    public function getContentCount($filters = []) {
        $whereClause = [];
        $params = [];

        if (!empty($filters['type'])) {
            $whereClause[] = "type = :type";
            $params[':type'] = $filters['type'];
        }
        if (!empty($filters['user_id'])) {
            $whereClause[] = "user_id = :user_id";
            $params[':user_id'] = $filters['user_id'];
        }
        if (!empty($filters['category'])) {
            $whereClause[] = "category = :category";
            $params[':category'] = $filters['category'];
        }
        if (!empty($filters['status'])) {
            $whereClause[] = "status = :status";
            $params[':status'] = $filters['status'];
        }

        $query = "SELECT COUNT(*) FROM content";
        if (!empty($whereClause)) {
            $query .= " WHERE " . implode(" AND ", $whereClause);
        }

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }
}
?>