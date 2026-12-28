#!/bin/bash
# SIFT 阈值校准测试
cd /www/wwwroot/139.196.185.197_7070/doo/server/uploads
SM=/www/wwwroot/139.196.185.197_7070/doo/server/image_service/sift_match.py

run() {
  local a="$1" b="$2" label="$3"
  echo "== $label: $a vs $b =="
  python3 "$SM" "$a" "$b" 2>/dev/null
}

run "622cb29e15fa64788f8951a73b240010.png" "288fb5ba4ee928101a4cb87ee99e1e7d.png" "同组3-8"
run "5aae9c32b00228b7961916a9f850dd47.png" "0df2bcff9e7842ea3d50b1bf5a9435ac.png" "同组4-119"
run "3d029882bd7e049c16e012a3188b723e.jpg" "0a7b19400e297205d57ef7e93357a5ce.jpg" "同组6-128"
run "78d6fed2e680a1c6b2568870d8d0c474.png" "dcbfa486c68b27710305d559610629ca.png" "同组12-123"
run "45a2d2ca806efe33cfdf7dc4681f6801.png" "c14fbb05f1652f96c30ec98adf9edc1b.png" "同组125-130"
run "80c8731084a388c748e939bcd2efba2f.jpg" "622cb29e15fa64788f8951a73b240010.png" "异图2-3"
run "80c8731084a388c748e939bcd2efba2f.jpg" "9ac96e39e219306cbb3487d2cfb15048.jpg" "异图2-10"
