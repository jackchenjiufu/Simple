#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
image_service.py - DOO 图片智能服务(SIFT 精匹配 + 相似分组复核)
端口 8090,Flask + OpenCV(headless)

端点:
  GET  /health                健康检查
  POST /sift_match            两张图 SIFT 匹配
        {"path_a": "/abs/a.jpg", "path_b": "/abs/b.jpg", "ratio": 0.75, "min_good": 8}
        -> {"code":0, "good_matches":N, "similar":bool, "keypoints_a":N, "keypoints_b":N}
  POST /sift_group            一组图两两匹配,输出相似对
        {"paths": ["/abs/a.jpg", ...], "ratio": 0.75, "min_good": 8}
        -> {"code":0, "similar_pairs": [[i,j,good], ...], "sizes": [...]}

cv2 懒加载:启动不 import,首次请求才加载,降低常驻内存。
"""
import json
import os
import sys
import threading

from flask import Flask, request, jsonify

app = Flask(__name__)
_lock = threading.Lock()
_cv2 = None

def get_cv2():
    global _cv2
    if _cv2 is None:
        with _lock:
            if _cv2 is None:
                import cv2
                _cv2 = cv2
    return _cv2

def sift_features(path):
    cv2 = get_cv2()
    img = cv2.imread(path, cv2.IMREAD_GRAYSCALE)
    if img is None:
        return None, None
    sift = cv2.SIFT_create()
    kp, des = sift.detectAndCompute(img, None)
    return kp, des

def sift_match(path_a, path_b, ratio=0.75, min_good=8):
    cv2 = get_cv2()
    ka, da = sift_features(path_a)
    if da is None or len(da) < 2:
        return {"error": "无法解码或特征点不足: " + path_a}
    kb, db = sift_features(path_b)
    if db is None or len(db) < 2:
        return {"error": "无法解码或特征点不足: " + path_b}
    bf = cv2.BFMatcher(cv2.NORM_L2)
    matches = bf.knnMatch(da, db, k=2)
    good = [m for m in matches if len(m) == 2 and m[0].distance < ratio * m[1].distance]
    return {
        "keypoints_a": len(ka),
        "keypoints_b": len(kb),
        "total_matches": len(matches),
        "good_matches": len(good),
        "similar": len(good) >= min_good,
    }

@app.route("/health")
def health():
    return jsonify({"code": 0, "status": "ok", "cv2_loaded": _cv2 is not None})

@app.route("/sift_match", methods=["POST"])
def api_sift_match():
    data = request.get_json(silent=True) or {}
    pa = data.get("path_a", "")
    pb = data.get("path_b", "")
    if not pa or not pb:
        return jsonify({"code": 1, "error": "path_a/path_b 必填"})
    if not (os.path.isfile(pa) and os.path.isfile(pb)):
        return jsonify({"code": 1, "error": "文件不存在"})
    try:
        r = sift_match(pa, pb, float(data.get("ratio", 0.75)), int(data.get("min_good", 8)))
        if "error" in r:
            return jsonify({"code": 1, "error": r["error"]})
        return jsonify({"code": 0, **r})
    except Exception as e:
        return jsonify({"code": 1, "error": str(e)})

@app.route("/sift_group", methods=["POST"])
def api_sift_group():
    data = request.get_json(silent=True) or {}
    paths = data.get("paths", [])
    if not isinstance(paths, list) or len(paths) < 2:
        return jsonify({"code": 1, "error": "paths 至少 2 个"})
    if len(paths) > 60:
        return jsonify({"code": 1, "error": "单次最多 60 张"})
    ratio = float(data.get("ratio", 0.75))
    min_good = int(data.get("min_good", 8))
    sizes = []
    for p in paths:
        sizes.append(os.path.isfile(p) and os.path.getsize(p) or 0)
    similar_pairs = []
    n = len(paths)
    try:
        for i in range(n):
            for j in range(i + 1, n):
                r = sift_match(paths[i], paths[j], ratio, min_good)
                if r.get("similar"):
                    similar_pairs.append([i, j, r["good_matches"]])
        return jsonify({"code": 0, "similar_pairs": similar_pairs, "sizes": sizes})
    except Exception as e:
        return jsonify({"code": 1, "error": str(e)})

if __name__ == "__main__":
    port = int(os.environ.get("IMAGE_SERVICE_PORT", 8090))
    app.run(host="127.0.0.1", port=port, threaded=True)
