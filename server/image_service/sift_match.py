#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
sift_match.py - SIFT 图片精匹配(CLI 一次性进程,内存受限机器友好)

用法:
  python3 sift_match.py <path_a> <path_b> [ratio=0.75] [min_good=8] [max_side=640]
输出:
  单行 JSON {good_matches, similar, keypoints_a, keypoints_b, total_matches, size_a, size_b}

设计要点(1.6G 内存机器实测教训):
  - 一次性进程:跑完即退,内存即时释放,不常驻
  - 缩图到 max_side 后再提特征,峰值内存砍到 1/10
  - 进程内 ulimit -v 限制虚拟内存,超限即崩,不会打爆系统
"""
import sys
import json

def main():
    pa, pb = sys.argv[1], sys.argv[2]
    ratio = float(sys.argv[3]) if len(sys.argv) > 3 else 0.75
    min_good = int(sys.argv[4]) if len(sys.argv) > 4 else 8
    max_side = int(sys.argv[5]) if len(sys.argv) > 5 else 640

    try:
        import resource
        resource.setrlimit(resource.RLIMIT_AS, (1200 * 1024 * 1024, 1200 * 1024 * 1024))  # 1.2GB 虚拟内存硬限(OpenCV 5.0 地址空间基线高,512MB 会误杀)
    except Exception:
        pass

    import cv2  # 延迟 import,让 ulimit 先生效

    def feats(p):
        img = cv2.imread(p, cv2.IMREAD_GRAYSCALE)
        if img is None:
            return None, None, None
        h, w = img.shape
        scale = max_side / max(h, w)
        if scale < 1.0:
            img = cv2.resize(img, (max(1, int(w * scale)), max(1, int(h * scale))),
                             interpolation=cv2.INTER_AREA)
        sift = cv2.SIFT_create()
        kp, des = sift.detectAndCompute(img, None)
        return kp, des, (h, w)

    ka, da, sa = feats(pa)
    kb, db, sb = feats(pb)
    if da is None or db is None:
        print(json.dumps({"error": "decode fail", "size_a": sa, "size_b": sb}))
        return
    if len(da) < 2 or len(db) < 2:
        print(json.dumps({"error": "特征点不足", "keypoints_a": len(ka) if ka is not None else 0,
                          "keypoints_b": len(kb) if kb is not None else 0}))
        return

    bf = cv2.BFMatcher(cv2.NORM_L2)
    matches = bf.knnMatch(da, db, k=2)
    good = [m for m in matches if len(m) == 2 and m[0].distance < ratio * m[1].distance]
    total = len(matches)
    good_n = len(good)
    # RANSAC 几何校验:同源图匹配点满足单应关系,随机误匹配被剔除
    inliers = 0
    if good_n >= 8:
        import numpy as np
        src = np.float32([ka[m[0].queryIdx].pt for m in good]).reshape(-1, 1, 2)
        dst = np.float32([kb[m[0].trainIdx].pt for m in good]).reshape(-1, 1, 2)
        H, mask = cv2.findHomography(src, dst, cv2.RANSAC, 5.0)
        if mask is not None:
            inliers = int(mask.sum())
    # 判定:几何内点 >=15(同主题/同图) 或 高通过率完全匹配(特征点少的图走这条)
    similar = (inliers >= 15) or (good_n >= 10 and total > 0 and good_n / total >= 0.5)
    print(json.dumps({
        "good_matches": good_n,
        "inliers": inliers,
        "similar": similar,
        "keypoints_a": len(ka),
        "keypoints_b": len(kb),
        "total_matches": total,
        "size_a": sa,
        "size_b": sb,
    }))

if __name__ == "__main__":
    main()
