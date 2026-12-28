import { IsNotEmpty } from 'class-validator';

/** POST /login 入参校验：保持原有规则与提示（缺失/空串均回「用户名和密码不能为空」） */
export class LoginDto {
  @IsNotEmpty({ message: '用户名和密码不能为空' })
  username!: string;

  @IsNotEmpty({ message: '用户名和密码不能为空' })
  password!: string;

  device_id?: string;
  device_name?: string;

  [key: string]: unknown;
}
