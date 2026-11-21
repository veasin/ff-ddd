<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\container;

/**
 * ff-ddd 四态入口（0.4.0 起取代 ddd 基类）。
 *
 *   ddd(string $name)            实例化已定义概念，返回 concept 节点
 *   ddd(string $name, array|string $config)  定义 / 覆盖概念（数组或 lv1 类名）
 *   ddd(string $name, null)      删除该概念定义
 *   ddd(null, array $config)     设置 source 项目默认值（按顶层项覆盖；空数组清空）
 *
 * 定义与默认源直接写入 ff\container 保留键位，本包不再提供 registry/reset/source 公共 API。
 * 键：^#ddd.$name（定义）、^#ddd（前缀读取即注册表）、^#ddd-source（默认源）。
 */
function ddd(?string $name, array|string|null $config = null): ?concept{
	$argc = func_num_args();
	// 态 4：默认源 ddd(null, config)
	if($name === null){
		if($argc >= 2){
			if(!is_array($config) || $config === []) container('^#ddd-source', []);
			else foreach($config as $k => $v) container("^#ddd-source.$k", $v);
		}
		return null;
	}
	// 态 1：实例化 ddd(name)
	if($argc === 1) return concept::make($name);
	// 态 3：删除定义 ddd(name, null)
	if($config === null){
		container("^#ddd.$name", null);
		return null;
	}
	// 态 2：定义 ddd(name, config)
	$norm = is_string($config) ? $config : concept::normalize($name, $config);
	container("^#ddd.$name", $norm);
	return null;
}
